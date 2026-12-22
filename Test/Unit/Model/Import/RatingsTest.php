<?php
/**
 * Copyright © Emplifi, Inc. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace TurnTo\SocialCommerce\Test\Unit\Model\Import;

use ArrayIterator;
use Magento\Catalog\Model\Product as CatalogProduct;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use TurnTo\SocialCommerce\Logger\Monolog;
use TurnTo\SocialCommerce\Model\Config;
use TurnTo\SocialCommerce\Model\Import\Ratings;
use TurnTo\SocialCommerce\Model\Product;
use TurnTo\SocialCommerce\Setup\InstallHelper;

class RatingsTest extends TestCase
{
    /**
     * @var Config
     */
    protected $config;

    /**
     * @var Monolog
     */
    protected $logger;

    /**
     * @var ProductFactory
     */
    protected $productFactory;

    /**
     * @var ProductResource
     */
    protected $productResource;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var CollectionFactory
     */
    protected $productCollectionFactory;

    /**
     * @var Product
     */
    protected $product;

    /**
     * @var TestableRatings
     */
    protected $ratings;

    /**
     * @var string[]
     */
    protected $tempFiles = [];

    protected function setUp(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->logger = $this->createMock(Monolog::class);
        $this->productFactory = $this->createStub(ProductFactory::class);
        $this->productResource = $this->createStub(ProductResource::class);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->productCollectionFactory = $this->createMock(CollectionFactory::class);
        $this->product = $this->createStub(Product::class);

        $this->config->method('getIsEnabled')->willReturn(true);
        $this->config->method('getConfigBool')->willReturnCallback(
            function (string $path): bool {
                return $path === Config::AVERAGE_RATING_IMPORT_ENABLED;
            }
        );

        $this->product->method('turnToSafeDecoding')->willReturnArgument(0);

        $optionMap = [
            InstallHelper::ONE_STAR_LABEL => '101',
            InstallHelper::TWO_STAR_LABEL => '102',
            InstallHelper::THREE_STAR_LABEL => '103',
            InstallHelper::FOUR_STAR_LABEL => '104',
            InstallHelper::FIVE_STAR_LABEL => '105',
        ];
        $source = $this->createStub(AbstractSource::class);
        $source->method('getOptionId')->willReturnCallback(
            function ($label) use ($optionMap) {
                return $optionMap[$label] ?? null;
            }
        );
        $attribute = $this->createStub(AbstractAttribute::class);
        $attribute->method('getSource')->willReturn($source);
        $this->productResource->method('getAttribute')->willReturn($attribute);

        $this->ratings = new TestableRatings(
            $this->config,
            $this->logger,
            $this->productFactory,
            $this->productResource,
            $this->storeManager,
            $this->productCollectionFactory,
            $this->product
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    protected function createStore(int $storeId, string $storeCode): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($storeId);
        $store->method('getCode')->willReturn($storeCode);

        return $store;
    }

    protected function createTempFeedFile(string $xml): string
    {
        $path = tempnam(sys_get_temp_dir(), 'turnto_ratings_test_');
        file_put_contents($path, $xml);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param string $sku
     * @param int|null $reviewCount
     * @param float|null $rating
     * @param array $dataStore Reference to inspect mutated product data
     * @return CatalogProduct
     */
    protected function createCatalogProduct(
        string $sku,
        $reviewCount,
        $rating,
        array &$dataStore = []
    ): CatalogProduct {
        $dataStore = [
            InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE => $reviewCount,
            InstallHelper::RATING_ATTRIBUTE_CODE => $rating,
            InstallHelper::AVERAGE_RATING_ATTRIBUTE_CODE => $rating > 0 ? '101,102' : '0',
        ];

        $product = $this->createStub(CatalogProduct::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getData')->willReturnCallback(
            function ($key = '') use (&$dataStore) {
                return $dataStore[$key] ?? null;
            }
        );
        $product->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$dataStore, $product) {
                $dataStore[$key] = $value;

                return $product;
            }
        );
        $product->method('getOrigData')->willReturnCallback(
            function ($key = null) {
                return $key === Ratings::WEBSITE_IDS ? [1] : null;
            }
        );
        $product->method('getWebsiteIds')->willReturn([1]);

        return $product;
    }

    protected function createProductCollection(array $products): Collection
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('setStoreId')->willReturnSelf();
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('addStoreFilter')->willReturnSelf();
        $collection->method('setFlag')->willReturnSelf();
        $collection->method('load')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new ArrayIterator($products));

        return $collection;
    }

    public function testResetProductsSetsStoreIdBeforeFilteringAndUsesPositiveThreshold(): void
    {
        $store = $this->createStore(2, 'fr');

        $keptData = [];
        $keptProduct = $this->createCatalogProduct('SKU-KEEP', 3, 4.0, $keptData);

        $removedData = [];
        $removedProduct = $this->createCatalogProduct('SKU-REMOVED', 2, 2.5, $removedData);

        $callOrder = [];
        $capturedFilter = null;
        $capturedJoinType = null;

        $collection = $this->createMock(Collection::class);
        $collection->expects($this->once())
            ->method('setStoreId')
            ->with(2)
            ->willReturnCallback(function () use (&$callOrder, $collection) {
                $callOrder[] = 'setStoreId';

                return $collection;
            });
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->expects($this->once())
            ->method('addAttributeToFilter')
            ->willReturnCallback(
                function ($filter, $condition = '', $joinType = 'inner') use (
                    &$callOrder,
                    &$capturedFilter,
                    &$capturedJoinType,
                    $collection
                ) {
                    $callOrder[] = 'addAttributeToFilter';
                    $capturedFilter = $filter;
                    $capturedJoinType = $joinType;

                    return $collection;
                }
            );
        $collection->expects($this->once())
            ->method('addStoreFilter')
            ->with($store)
            ->willReturnCallback(function () use (&$callOrder, $collection) {
                $callOrder[] = 'addStoreFilter';

                return $collection;
            });
        $collection->expects($this->once())
            ->method('setFlag')
            ->with('has_stock_status_filter', false)
            ->willReturnSelf();
        $collection->expects($this->once())
            ->method('load')
            ->willReturnSelf();
        $collection->method('getIterator')->willReturn(new ArrayIterator([$keptProduct, $removedProduct]));

        $this->productCollectionFactory->expects($this->once())
            ->method('create')
            ->willReturn($collection);

        $savedAttributes = [];
        $this->productResource->method('saveAttribute')->willReturnCallback(
            function (CatalogProduct $product, string $attributeCode) use (&$savedAttributes) {
                $savedAttributes[$product->getSku()][] = $attributeCode;

                return $this->productResource;
            }
        );

        $this->logger->expects($this->never())->method('error');

        $this->ratings->callResetProducts([2 => ['SKU-KEEP' => true]], $store);

        $this->assertSame(['setStoreId', 'addAttributeToFilter', 'addStoreFilter'], $callOrder);
        $this->assertSame(
            [
                [
                    'attribute' => InstallHelper::RATING_ATTRIBUTE_CODE,
                    'gt' => 0,
                ],
                [
                    'attribute' => InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE,
                    'gt' => 0,
                ],
            ],
            $capturedFilter
        );
        $this->assertSame('left', $capturedJoinType);

        $this->assertArrayNotHasKey('SKU-KEEP', $savedAttributes);
        $this->assertSame(
            [
                InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE,
                InstallHelper::RATING_ATTRIBUTE_CODE,
                InstallHelper::AVERAGE_RATING_ATTRIBUTE_CODE,
            ],
            $savedAttributes['SKU-REMOVED'] ?? []
        );
        $this->assertSame(0, $removedData[InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE]);
        $this->assertSame(0, $removedData[InstallHelper::RATING_ATTRIBUTE_CODE]);
        $this->assertSame('0', $removedData[InstallHelper::AVERAGE_RATING_ATTRIBUTE_CODE]);
    }

    public function testCronDownloadFeedResetsProductWithZeroReviewCountInFeed(): void
    {
        $store = $this->createStore(1, 'en');
        $this->storeManager->method('getStores')->willReturn([$store]);

        $feedPath = $this->createTempFeedFile(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<export><products>'
            . '<product sku="SKU-KEEP" review_count="5">4.5</product>'
            . '<product sku="SKU-ZERO" review_count="0">0.0</product>'
            . '</products></export>'
        );
        $this->ratings->setFeedAddressForStore(1, $feedPath);

        $keepData = [];
        $keepProduct = $this->createCatalogProduct('SKU-KEEP', 5, 4.5, $keepData);

        $zeroData = [];
        $zeroProduct = $this->createCatalogProduct('SKU-ZERO', 2, 3.0, $zeroData);

        $updateCollection = $this->createProductCollection([$keepProduct, $zeroProduct]);
        $resetCollection = $this->createProductCollection([$keepProduct, $zeroProduct]);

        $this->productCollectionFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls($updateCollection, $resetCollection);

        $savedSkus = [];
        $this->productResource->method('saveAttribute')->willReturnCallback(
            function (CatalogProduct $product) use (&$savedSkus) {
                $savedSkus[$product->getSku()] = true;

                return $this->productResource;
            }
        );

        $this->logger->expects($this->never())->method('error');

        $this->ratings->cronDownloadFeed();

        $this->assertArrayNotHasKey('SKU-KEEP', $savedSkus);
        $this->assertArrayHasKey('SKU-ZERO', $savedSkus);
        $this->assertSame(0, $zeroData[InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE]);
        $this->assertSame(0, $zeroData[InstallHelper::RATING_ATTRIBUTE_CODE]);
        $this->assertSame('0', $zeroData[InstallHelper::AVERAGE_RATING_ATTRIBUTE_CODE]);
    }

    public function testCronDownloadFeedResetsProductsWhenFeedHasEmptyProductsElement(): void
    {
        $store = $this->createStore(1, 'en');
        $this->storeManager->method('getStores')->willReturn([$store]);

        $feedPath = $this->createTempFeedFile(
            '<?xml version="1.0" encoding="UTF-8"?><export><products/></export>'
        );
        $this->ratings->setFeedAddressForStore(1, $feedPath);

        $removedData = [];
        $removedProduct = $this->createCatalogProduct('SKU-OLD', 4, 4.5, $removedData);

        $resetCollection = $this->createProductCollection([$removedProduct]);
        $this->productCollectionFactory->expects($this->once())
            ->method('create')
            ->willReturn($resetCollection);

        $this->logger->expects($this->never())->method('error');

        $this->ratings->cronDownloadFeed();

        $this->assertSame(0, $removedData[InstallHelper::REVIEW_COUNT_ATTRIBUTE_CODE]);
        $this->assertSame(0, $removedData[InstallHelper::RATING_ATTRIBUTE_CODE]);
        $this->assertSame('0', $removedData[InstallHelper::AVERAGE_RATING_ATTRIBUTE_CODE]);
    }

    public function testCronDownloadFeedLogsErrorAndSkipsResetWhenProductsElementMissing(): void
    {
        $store = $this->createStore(1, 'en');
        $this->storeManager->method('getStores')->willReturn([$store]);

        $feedPath = $this->createTempFeedFile(
            '<?xml version="1.0" encoding="UTF-8"?><export/>'
        );
        $this->ratings->setFeedAddressForStore(1, $feedPath);

        $this->productCollectionFactory->expects($this->never())->method('create');
        $this->logger->expects($this->once())->method('error');

        $this->ratings->cronDownloadFeed();
    }
}
