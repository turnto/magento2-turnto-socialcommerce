<?php
/**
 * Copyright © Emplifi, Inc. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace TurnTo\SocialCommerce\Test\Unit\Model\Import;

use Magento\Store\Api\Data\StoreInterface;
use TurnTo\SocialCommerce\Model\Import\Ratings;

/**
 * Testable subclass that routes feed addresses to local test fixtures and exposes resetProducts.
 */
class TestableRatings extends Ratings
{
    /**
     * @var array<int|string, string>
     */
    protected $feedAddressesByStoreId = [];

    /**
     * @param int|string $storeId
     * @param string $feedAddress
     * @return void
     */
    public function setFeedAddressForStore($storeId, string $feedAddress): void
    {
        $this->feedAddressesByStoreId[$storeId] = $feedAddress;
    }

    /**
     * @inheritDoc
     */
    public function getAggregateRatingsFeedAddress(StoreInterface $store)
    {
        if (isset($this->feedAddressesByStoreId[$store->getId()])) {
            return $this->feedAddressesByStoreId[$store->getId()];
        }

        return parent::getAggregateRatingsFeedAddress($store);
    }

    /**
     * @param array $feedProducts
     * @param StoreInterface $store
     * @return void
     */
    public function callResetProducts(array $feedProducts, StoreInterface $store): void
    {
        $this->resetProducts($feedProducts, $store);
    }
}
