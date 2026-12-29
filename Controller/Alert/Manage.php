<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Alert;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Management\Form;
use KramKit\ProductAlerts\Model\Management\Manager;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\TemplateFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    /**
     * Prepare the private page for confirmation, cancellation or guest management.
     *
     * @param Http $request
     * @param Validator $validator
     * @param FormKey $formKey
     * @param Alerts $alerts
     * @param StoreManagerInterface $stores
     * @param RawFactory $results
     * @param TemplateFactory $templates
     * @param Manager $manager
     * @param Form $form
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Http $request,
        private readonly Validator $validator,
        private readonly FormKey $formKey,
        private readonly Alerts $alerts,
        private readonly StoreManagerInterface $stores,
        private readonly RawFactory $results,
        private readonly TemplateFactory $templates,
        private readonly Manager $manager,
        private readonly Form $form,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Display the link and apply changes only on a validated POST.
     *
     * @return Raw
     */
    public function execute(): Raw
    {
        $post = $this->request->isPost();
        $params = $post ? $this->request->getPostValue() : $this->request->getParams();
        $token = $params['token'] ?? '';
        $action = $params['action'] ?? '';
        $valid = is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token)
            && in_array($action, ['confirm', 'cancel', 'manage'], true);
        $key = $this->formKey->getFormKey();
        $view = [
            'action' => $valid ? $action : '',
            'token' => $valid ? $token : '',
            'key' => $key,
            'legacy_form' => false,
            'manage_url' => '',
            'details' => null,
            'actions_html' => '',
            'message' => '',
            'error' => '',
        ];

        // Keep bearer links off pages containing analytics, ads and other third-party assets.
        $block = $this->templates->create()->setNameInLayout('kramkit.alert.manage')
            ->setTemplate('KramKit_ProductAlerts::manage.phtml');

        if ($valid && $action === 'manage') {
            $scope = $this->manager->guest($token);
            if ($post) {
                try {
                    if (!is_string($params['form_key'] ?? null) || !$this->validator->validate($this->request)) {
                        throw new LocalizedException(__('Reload the alert and try again.'));
                    }
                    [$revision, $operation, $input] = $this->form->parse($params);
                    $changed = $this->manager->change($scope, $revision, $operation, $input);
                    $view['message'] = $this->form->success($operation);
                    $view['details'] = $operation === 'edit' ? null : $changed;
                } catch (LocalizedException $e) {
                    $view['error'] = $e->getMessage();
                    $view['details'] = $this->manager->get($scope);
                } catch (\Throwable $e) {
                    $this->logger->error('Unable to update guest product alert.', ['type' => $e::class]);
                    $view['error'] = (string)__('We could not update the alert. Try again later.');
                }
            } else {
                $view['details'] = $this->manager->get($scope);
            }

            if ($view['details'] !== null) {
                $controls = $this->templates->create()->setNameInLayout('kramkit.alert.manage.actions')
                    ->setTemplate('KramKit_ProductAlerts::account/actions.phtml')
                    ->setData('controls', [
                        'alert' => $view['details'],
                        'form_key' => $key,
                        'post_url' => $block->getUrl('productalerts/alert/manage', [
                            '_nosid' => true,
                            '_scope_to_url' => true,
                        ]),
                        'token' => $token,
                    ]);
                $view['actions_html'] = $controls->toHtml();
            }
        } elseif ($valid && !$post) {
            $view['legacy_form'] = true;
            if ($action === 'cancel' && $this->manager->get($this->manager->guest($token)) !== null) {
                $view['manage_url'] = $block->getUrl('productalerts/alert/manage', [
                    '_nosid' => true, '_scope_to_url' => true, '_query' => ['action' => 'manage', 'token' => $token],
                ]);
            }
        } elseif ($valid && is_string($params['form_key'] ?? null) && $this->validator->validate($this->request)
            && $this->alerts->manage((int)$this->stores->getStore()->getId(), $action, $token)
        ) {
            $view['message'] = (string)($action === 'confirm'
                ? __('Your alert is active.')
                : __('Your alert was removed.'));
        }

        $block->setData('alert', $view);
        return $this->results->create()
            ->setHeader('Content-Type', 'text/html; charset=UTF-8', true)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
            ->setContents($block->toHtml());
    }
}
