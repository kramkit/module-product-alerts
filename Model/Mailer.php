<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use KramKit\ProductAlerts\Model\Delivery\Provider;
use Magento\Email\Model\Template;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    /**
     * @param TransportBuilderFactory $builders
     * @param ScopeConfigInterface $config
     * @param StoreManagerInterface $stores
     * @param Provider $provider
     */
    public function __construct(
        private readonly TransportBuilderFactory $builders,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly Provider $provider
    ) {
    }

    /**
     * Respect Magento’s email switch before preparing or attempting a handoff.
     *
     * @param int $storeId
     */
    public function enabled(int $storeId): bool
    {
        return !$this->config->isSetFlag(Template::XML_PATH_SYSTEM_SMTP_DISABLE, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Send a confirmation for a newly created or edited request.
     *
     * @param int $storeId
     * @param string $email
     * @param string $label
     * @param string $condition
     * @param string $confirmUrl
     * @param string $cancelUrl
     * @param string $manageUrl
     */
    public function confirmation(
        int $storeId,
        #[\SensitiveParameter] string $email,
        string $label,
        string $condition,
        #[\SensitiveParameter] string $confirmUrl,
        #[\SensitiveParameter] string $cancelUrl,
        #[\SensitiveParameter] string $manageUrl = ''
    ): void {
        $transport = $this->prepare('confirmation', $storeId, $email, [
            'product_label' => $label, 'condition' => $condition, 'confirm_url' => $confirmUrl,
            'cancel_url' => $cancelUrl, 'manage_url' => $manageUrl,
        ]);
        $this->send($transport, $storeId, hash('sha256', $confirmUrl));
    }

    /**
     * Preparation must never call the provider. Only this phase can be safely retried.
     *
     * @param string $template
     * @param int $storeId
     * @param string $email
     * @param array $variables
     */
    public function prepare(
        string $template,
        int $storeId,
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] array $variables
    ): TransportInterface {
        if (!$this->enabled($storeId)) {
            throw new MailException(__('Email delivery is disabled for this store.'));
        }
        $value = fn(string $path) => $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        $variables['language_tag'] = str_replace('_', '-', (string)($value('general/locale/code') ?: 'en'));
        $old = $this->stores->getStore()->getId();
        $this->stores->setCurrentStore($storeId);
        try {
            return $this->builders->create()
                ->setTemplateIdentifier($value('kramkit_alerts/general/' . $template))
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars($variables)
                ->setFromByScope($value('kramkit_alerts/general/identity'), $storeId)
                ->addTo($email)
                ->getTransport();
        } finally {
            $this->stores->setCurrentStore($old);
        }
    }

    /**
     * Run the provider in the alert store and restore the previous store on failure.
     *
     * @param TransportInterface $transport
     * @param int $storeId
     * @param string $intent
     */
    public function send(TransportInterface $transport, int $storeId, string $intent): void
    {
        $old = $this->stores->getStore()->getId();
        $this->stores->setCurrentStore($storeId);
        try {
            $this->provider->deliver($transport, $intent);
        } finally {
            $this->stores->setCurrentStore($old);
        }
    }
}
