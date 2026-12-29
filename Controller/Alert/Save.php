<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Alert;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Storefront\SelectionInput;
use KramKit\ProductAlerts\Model\Subscribe;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

class Save implements HttpPostActionInterface
{
    /**
     * @param Http $request
     * @param Validator $formKey
     * @param Subscribe $subscribe
     * @param ManagerInterface $messages
     * @param RedirectFactory $redirects
     * @param LoggerInterface $logger
     * @param SelectionInput $input
     */
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly Subscribe $subscribe,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirects,
        private readonly LoggerInterface $logger,
        private readonly SelectionInput $input
    ) {
    }

    /**
     * Validate explicit consent and the posted review before requesting confirmation.
     */
    public function execute()
    {
        $post = (array)$this->request->getPostValue();
        $id = 0;
        try {
            $id = $this->input->productId($post['id'] ?? '');
            $this->submit($id, $post);
            $this->messages->addSuccessMessage(__('For a new request, check your email and confirm within 24 hours.'));
        } catch (InvalidArgumentException $e) {
            $this->messages->addErrorMessage(match ($e->getMessage()) {
                'Reload the form and try again.' => __('Reload the form and try again.'),
                'Consent is required.' => __('Select the consent checkbox to request an alert.'),
                'Selection changed.' => __('The price or availability changed. Review the selection and try again.'),
                'Enter a value only for the chosen alert.' => __('Enter a value only for the chosen alert.'),
                'The target must be below the baseline.' => __('Enter a target below the current catalog subtotal.'),
                'The percentage must be greater than zero and at most 100.' =>
                    __('Enter a percentage above 0 and up to 100.'),
                default => __('Review your selection, email address and alert condition, then try again.'),
            });
        } catch (NoSuchEntityException) {
            $this->messages->addErrorMessage(__('This selection is unavailable. Choose another item.'));
        } catch (\Throwable $e) {
            $this->logger->error('Unable to request a product alert.', ['type' => $e::class]);
            $this->messages->addErrorMessage(__('We could not set up the alert. Please try again later.'));
        }
        return $id > 0
            ? $this->redirects->create()->setPath('productalerts/alert/index', ['id' => $id, 'choose' => '1'])
            : $this->redirects->create()->setPath('/');
    }

    /**
     * Validate the posted fields before passing the selection to the subscription service.
     *
     * @param int $id
     * @param array $post
     * @throws InvalidArgumentException
     */
    private function submit(int $id, #[\SensitiveParameter] array $post): void
    {
        if (!is_string($post['form_key'] ?? null) || !$this->formKey->validate($this->request)) {
            throw new InvalidArgumentException('Reload the form and try again.');
        }
        if (($post['consent'] ?? null) !== '1') {
            throw new InvalidArgumentException('Consent is required.');
        }
        $kind = $post['kind'] ?? '';
        $email = $post['email'] ?? '';
        $review = $post['review'] ?? '';
        if (!in_array($kind, ['stock', 'drop', 'percent', 'target'], true)
            || !is_string($email) || !is_string($review) || !preg_match('/\A[a-f0-9]{64}\z/', $review)
        ) {
            throw new InvalidArgumentException('Invalid request.');
        }
        $percent = $post['percent'] ?? '';
        $target = $post['target'] ?? '';
        if (!is_string($percent) || !is_string($target)
            || ($kind !== 'target' && $target !== '') || ($kind !== 'percent' && $percent !== '')
        ) {
            throw new InvalidArgumentException('Enter a value only for the chosen alert.');
        }
        $threshold = match ($kind) {
            'percent' => $percent,
            'target' => $target,
            default => null,
        };
        $picks = array_key_exists('selection', $post)
            ? $this->input->decode($post['selection'])
            : ($post['pick'] ?? []);
        if (!is_array($picks)) {
            throw new InvalidArgumentException('Invalid product selection.');
        }
        $this->subscribe->request(
            $id,
            $picks,
            $kind,
            $threshold,
            $email,
            $review,
            ($post['remind'] ?? null) === '1',
            ($post['tracking'] ?? null) === '1' && !isset($picks['options']) && !isset($picks['giftcard_amount'])
        );
    }
}
