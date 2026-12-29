<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Integration;

use Magento\Bundle\Api\Data\LinkInterface as BundleLink;
use Magento\Bundle\Api\Data\LinkInterfaceFactory as BundleLinkFactory;
use Magento\Bundle\Api\Data\OptionInterfaceFactory as BundleOptionFactory;
use Magento\Bundle\Model\Product\Price as BundlePrice;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Downloadable\Api\Data\File\ContentInterfaceFactory;
use Magento\Downloadable\Api\Data\LinkInterfaceFactory as DownloadLinkFactory;
use Magento\Downloadable\Model\Link;
use Magento\Downloadable\Model\Product\Type as DownloadType;
use Magento\Framework\ObjectManagerInterface;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/**
 * Creates synthetic catalog records for a disposable Magento integration database.
 * The caller is responsible for indexing before checking storefront salability.
 */
final class CatalogFixture
{
    public function __construct(private readonly ObjectManagerInterface $om)
    {
    }

    /**
     * @return array{simple:int, virtual:int, downloadable:int, configurable:int, grouped:int, bundle:int}
     */
    public function create(int $websiteId): array
    {
        if ($websiteId <= 0) {
            throw new RuntimeException('A non-admin website is required.');
        }
        $this->om->get(StoreManagerInterface::class)->getWebsite($websiteId);

        // Reuse an enabled configurable without changing its data or children.
        $configurables = $this->om->get(CollectionFactory::class)->create();
        $configurables->setStoreId(0)
            ->addAttributeToFilter('type_id', 'configurable')
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addWebsiteFilter($websiteId)
            ->setOrder('entity_id', 'ASC')
            ->setPageSize(1);
        $configurableId = (int)$configurables->getFirstItem()->getId();
        if ($configurableId === 0) {
            throw new RuntimeException('The fixture requires an enabled configurable on the requested website.');
        }

        $prefix = 'kk-alert-fixture-' . bin2hex(random_bytes(8));
        $simple = $this->save($this->product($websiteId, Type::TYPE_SIMPLE, $prefix . '-simple', 'Simple', '19.95'));
        $virtual = $this->save($this->product($websiteId, Type::TYPE_VIRTUAL, $prefix . '-virtual', 'Virtual', '12.50'));

        $download = $this->product($websiteId, DownloadType::TYPE_DOWNLOADABLE, $prefix . '-download', 'Download', '24.00');
        $download->setLinksPurchasedSeparately(true);
        $links = [];
        foreach (['Guide' => '3.00', 'Worksheet' => '4.00'] as $title => $price) {
            $content = $this->om->get(ContentInterfaceFactory::class)->create();
            $content->setName(strtolower($title) . '.txt')
                ->setFileData(base64_encode('Synthetic product ' . $title . '.'));
            $link = $this->om->get(DownloadLinkFactory::class)->create();
            $link->setTitle($title)
                ->setLinkType('file')
                ->setLinkFileContent($content)
                ->setIsShareable(Link::LINK_SHAREABLE_CONFIG)
                ->setPrice($price)
                ->setNumberOfDownloads(0)
                ->setSortOrder(count($links) * 10);
            $link->setStoreId(0)->setWebsiteId($websiteId)->setProductWebsiteIds([$websiteId]);
            $links[] = $link;
        }
        $extension = $download->getExtensionAttributes();
        $extension->setDownloadableProductLinks($links);
        $download->setExtensionAttributes($extension);
        $download = $this->save($download);

        $grouped = $this->product($websiteId, Grouped::TYPE_CODE, $prefix . '-grouped', 'Grouped', null);
        $groupLinks = [];
        foreach ([$simple, $virtual] as $child) {
            $link = $this->om->get(ProductLinkInterfaceFactory::class)->create();
            $link->setSku($grouped->getSku())
                ->setLinkType('associated')
                ->setLinkedProductSku($child->getSku())
                ->setLinkedProductType($child->getTypeId());
            $link->getExtensionAttributes()->setQty(1);
            $groupLinks[] = $link;
        }
        $grouped->setProductLinks($groupLinks);
        $grouped = $this->save($grouped);

        $bundle = $this->product($websiteId, Type::TYPE_BUNDLE, $prefix . '-bundle', 'Bundle', null);
        $bundle->setPriceType(BundlePrice::PRICE_TYPE_DYNAMIC)
            ->setSkuType(0)
            ->setWeightType(0)
            ->setPriceView(0)
            ->setShipmentType(0);
        $options = [];
        foreach (['Simple item' => $simple, 'Virtual item' => $virtual] as $title => $child) {
            $link = $this->om->get(BundleLinkFactory::class)->create();
            $link->setSku($child->getSku())
                ->setQty(1)
                ->setPosition(0)
                ->setIsDefault(true)
                ->setPriceType(BundleLink::PRICE_TYPE_FIXED)
                ->setPrice(0)
                ->setCanChangeQuantity(0);
            $option = $this->om->get(BundleOptionFactory::class)->create();
            $option->setSku($bundle->getSku())
                ->setTitle($title)
                ->setType('select')
                ->setRequired(true)
                ->setPosition(count($options))
                ->setProductLinks([$link]);
            $options[] = $option;
        }
        $extension = $bundle->getExtensionAttributes();
        $extension->setBundleProductOptions($options);
        $bundle->setExtensionAttributes($extension);
        $bundle = $this->save($bundle);

        return [
            'simple' => (int)$simple->getId(),
            'virtual' => (int)$virtual->getId(),
            'downloadable' => (int)$download->getId(),
            'configurable' => $configurableId,
            'grouped' => (int)$grouped->getId(),
            'bundle' => (int)$bundle->getId(),
        ];
    }

    private function product(int $websiteId, string $type, string $sku, string $name, ?string $price): Product
    {
        $product = $this->om->get(ProductFactory::class)->create();
        $product->setStoreId(0)
            ->setTypeId($type)
            ->setAttributeSetId($product->getDefaultAttributeSetId())
            ->setWebsiteIds([$websiteId])
            ->setName('Alert fixture ' . $name)
            ->setSku($sku)
            ->setStatus(Status::STATUS_ENABLED)
            ->setVisibility(Visibility::VISIBILITY_BOTH)
            ->setPrice($price)
            ->setStockData([
                'use_config_manage_stock' => 1,
                'qty' => 100,
                'is_qty_decimal' => 0,
                'is_in_stock' => 1,
            ]);
        return $product;
    }

    private function save(Product $product): ProductInterface
    {
        return $this->om->get(ProductRepositoryInterface::class)->save($product);
    }
}
