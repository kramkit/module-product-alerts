<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Alert;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Config;
use KramKit\ProductAlerts\Model\Storefront\SelectionInput;
use Magento\Catalog\Model\Product;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Store\Model\StoreManagerInterface;

class Index implements HttpGetActionInterface, HttpPostActionInterface
{
    private const OPTION_TYPES = [
        'drop_down', 'radio', 'checkbox', 'multiple', 'field', 'area', 'date', 'date_time', 'time',
    ];

    /**
     * @param Http $request
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param Catalog $catalog
     * @param Session $customer
     * @param PageFactory $pages
     * @param ForwardFactory $forward
     * @param Validator $formKey
     * @param SelectionInput $input
     * @param Msrp $msrp
     */
    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Catalog $catalog,
        private readonly Session $customer,
        private readonly PageFactory $pages,
        private readonly ForwardFactory $forward,
        private readonly Validator $formKey,
        private readonly SelectionInput $input,
        private readonly Msrp $msrp
    ) {
    }

    /**
     * Present the chooser or review a freshly resolved purchase selection.
     */
    public function execute()
    {
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        $customerId = $this->customer->isLoggedIn() ? (int)$this->customer->getCustomerId() : null;
        $groupId = (int)$this->customer->getCustomerGroupId();
        try {
            $id = $this->input->productId($this->request->getParam('id', ''));
            if (!$this->config->enabled($storeId) || $id < 1) {
                return $this->forward->create()->forward('noroute');
            }
            $product = $this->catalog->load($id, $groupId, true, $customerId);
            $groups = $this->catalog->groups($product, $customerId);
        } catch (InvalidArgumentException | NoSuchEntityException) {
            return $this->forward->create()->forward('noroute');
        }

        $type = (string)$product->getTypeId();
        $options = in_array($type, ['giftcard', 'grouped'], true) ? [] : $this->catalog->purchaseOptions($product);
        $supportedOptions = array_filter($options, static fn (array $option): bool =>
            in_array($option['type'], self::OPTION_TYPES, true));
        $blocked = array_filter(
            array_diff_key($options, $supportedOptions),
            static fn (array $option): bool => $option['required']
        );
        $giftCard = $this->giftCard($product, (int)$store->getWebsiteId(), (string)$store->getBaseCurrencyCode());
        $error = '';
        $draft = [];
        $offer = null;
        $selection = '';
        $post = $this->request->isPost();
        $params = $post ? $this->request->getPostValue() : $this->request->getQueryValue();
        $params = is_array($params) ? $params : [];
        $choose = !$post && $this->request->getParam('choose') === '1';
        $review = $post || (!$choose && ($this->request->getParam('review') === '1'
            || (!$groups && !$options && $type !== 'giftcard')));

        if ($post && (!is_string($params['form_key'] ?? null) || !$this->formKey->validate($this->request))) {
            $error = __('Reload the form and try again.');
        } elseif ($review && !$blocked) {
            try {
                $draft = $post
                    ? $this->input->fromChooser($type, $params)
                    : $this->input->fromProductPage(
                        $type,
                        $params,
                        $groups,
                        $supportedOptions,
                        $type === 'configurable'
                            ? fn (array $attributes): int => $this->variant($product, $attributes)
                            : null
                    );
                if ((!$post && $giftCard) || ($post && ($params['edit'] ?? null) === '1')) {
                    $review = false;
                }
                if ($review) {
                    $current = $this->catalog->resolve($id, $draft, $groupId, $customerId);
                    $selection = $this->input->encode($current->selection);
                    $offer = $current;
                }
            } catch (InvalidArgumentException $e) {
                $error = $this->selectionError($e);
            } catch (NoSuchEntityException) {
                $error = __('An item in this selection is unavailable. Choose another item.');
            }
        }

        $page = $this->pages->create();
        $page->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $page->setHeader('Referrer-Policy', 'no-referrer', true);
        $page->getConfig()->getTitle()->set(__('Product alerts'));
        $page->getLayout()->getBlock('kramkit.alert.form')->setData('alert', [
            'id' => $id,
            'name' => $product->getName(),
            'url' => $offer ? $this->purchaseUrl($offer->url, $offer->buyRequest) : $product->getProductUrl(false),
            'type' => $type,
            'offer' => $offer,
            'groups' => $groups,
            'options' => $supportedOptions,
            'blocked' => $blocked,
            'gift_card' => $giftCard,
            'draft' => $draft,
            'selection' => $selection,
            'error' => $error,
            'account' => $customerId !== null,
            'price' => $offer && (float)$offer->price > 0 && $this->config->enabled($storeId, 'drop'),
            'stock' => $offer && !$offer->salable && $this->config->enabled($storeId, 'stock'),
            'tracking' => $offer && $this->config->flag('tracking', $storeId)
                && !isset($offer->selection['options']) && !isset($offer->selection['giftcard_amount']),
        ]);
        return $page;
    }

    /**
     * Require a complete set of configured attributes before a native variant lookup.
     *
     * @param Product $product
     * @param array $attributes
     */
    private function variant(Product $product, array $attributes): int
    {
        $type = $product->getTypeInstance();
        $expected = [];
        foreach ($type->getUsedProductAttributes($product) as $attribute) {
            $expected[(int)$attribute->getId()] = true;
        }
        if (!$expected || array_diff_key($expected, $attributes) || array_diff_key($attributes, $expected)) {
            return 0;
        }
        $child = $type->getProductByAttributes($attributes, $product);
        return $child ? (int)$child->getId() : 0;
    }

    /**
     * Expose website denominations only when the shopper has price access.
     *
     * @param Product $product
     * @param int $websiteId
     * @param string $currency
     */
    private function giftCard(Product $product, int $websiteId, string $currency): array
    {
        if ($product->getTypeId() !== 'giftcard' || !$product->getData('product_alerts_show_price')
            || $this->msrp->canApplyMsrp($product)
        ) {
            return [];
        }
        $fixed = [];
        foreach ((array)$product->getGiftcardAmounts() as $row) {
            if (!is_array($row) || !isset($row['website_id'])
                || !in_array((int)$row['website_id'], [0, $websiteId], true)
            ) {
                continue;
            }
            $value = $row['website_value'] ?? $row['value'] ?? null;
            if (is_numeric($value) && is_finite((float)$value) && (float)$value > 0) {
                $fixed[] = (float)$value;
            }
        }
        $minimum = (float)$product->getOpenAmountMin();
        $maximum = (float)$product->getOpenAmountMax();
        sort($fixed, SORT_NUMERIC);
        return [
            'fixed' => array_unique($fixed),
            'open' => $product->getAllowOpenAmount() && $minimum > 0 && ($maximum <= 0 || $maximum >= $minimum),
            'min' => $minimum,
            'max' => $maximum,
            'currency' => $currency,
        ];
    }

    /**
     * Return to the product with numeric purchase options in the browser fragment.
     *
     * @param string $url
     * @param array $request
     */
    private function purchaseUrl(string $url, array $request): string
    {
        $picks = array_intersect_key($request, array_flip([
            'qty', 'options', 'bundle_option', 'bundle_option_qty', 'super_attribute', 'super_group', 'links',
        ]));
        $safe = true;
        array_walk_recursive($picks, static function (mixed $value) use (&$safe): void {
            $safe = $safe && (is_int($value) || is_float($value) || is_string($value))
                && preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,4})?\z/', (string)$value);
        });
        return $picks && $safe ? $url . '#alert=' . rawurlencode(json_encode($picks, JSON_THROW_ON_ERROR)) : $url;
    }

    /**
     * Map validation failures to translatable shopper instructions.
     *
     * @param InvalidArgumentException $error
     */
    private function selectionError(InvalidArgumentException $error): \Magento\Framework\Phrase
    {
        return match ($error->getMessage()) {
            'Enter a positive number with up to four decimal places.' =>
                __('Enter a positive quantity or amount with up to four decimal places.'),
            'Quantity does not meet the purchase requirements for this product.' =>
                __('This quantity is outside the purchase limits or does not match the required increment.'),
            'Invalid gift card amount.', 'Enter an amount for your gift card.' =>
                __('Choose a listed gift card amount or enter an amount within the displayed limits.'),
            'No valid gift card amount is available.' => __('Choose one of the listed gift card amounts.'),
            'This bundle component has a fixed quantity.' =>
                __('Use the listed quantity for any fixed bundle choice.'),
            'Enter the quantity for each bundle choice.' => __('Enter the quantity for each bundle choice.'),
            'Invalid customizable date or time option.' => __('Enter a valid date or time for your options.'),
            'Invalid customizable text option.', 'Customizable text option is too long.' =>
                __('Check your custom text and the character limit for each field.'),
            'Selection is too large.' => __('The selection is too large. Shorten your custom text and try again.'),
            default => __('Choose the items you want and complete all required options.'),
        };
    }
}
