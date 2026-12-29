<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Account;

use KramKit\ProductAlerts\Model\Management\Form;
use KramKit\ProductAlerts\Model\Management\Manager;
use Magento\Customer\Controller\AccountInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

class Save implements AccountInterface, HttpPostActionInterface
{
    /**
     * Prepare authenticated alert form handling and account feedback.
     *
     * @param Http $request
     * @param Session $session
     * @param Validator $validator
     * @param Form $form
     * @param Manager $manager
     * @param ManagerInterface $messages
     * @param RedirectFactory $redirects
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Http $request,
        private readonly Session $session,
        private readonly Validator $validator,
        private readonly Form $form,
        private readonly Manager $manager,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirects,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Apply the submitted change and return to My Alerts.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $redirect = $this->redirects->create()->setPath('productalerts/account/index', ['_scope_to_url' => true]);
        if (!$this->session->isLoggedIn()) {
            return $redirect->setPath('customer/account/login');
        }

        try {
            $post = $this->request->getPostValue();
            $id = $post['id'] ?? null;
            if (!is_string($id) || !is_string($post['form_key'] ?? null)
                || !$this->validator->validate($this->request)
            ) {
                throw new LocalizedException(__('Reload the alert and try again.'));
            }

            $scope = $this->manager->account((int)$this->session->getCustomerId(), $id);
            [$revision, $action, $input] = $this->form->parse($post);
            $this->manager->change($scope, $revision, $action, $input);
            $this->messages->addSuccessMessage($this->form->success($action));
        } catch (LocalizedException $e) {
            $this->messages->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Unable to update customer product alert.', ['type' => $e::class]);
            $this->messages->addErrorMessage(__('We could not update the alert. Try again later.'));
        }
        return $redirect;
    }
}
