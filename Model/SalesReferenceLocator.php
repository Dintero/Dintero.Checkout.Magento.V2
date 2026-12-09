<?php

declare(strict_types=1);

namespace Dintero\Checkout\Model;

use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Finds the quote or order behind a Dintero merchant reference.
 *
 * Magento only guarantees an increment id to be unique within one store (every store has its own sequence and
 * sales_order is unique on increment_id + store_id), so a reference is always resolved within a store.
 */
class SalesReferenceLocator
{
    /**
     * @var QuoteResource
     */
    private $quoteResource;

    /**
     * @var OrderResource
     */
    private $orderResource;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param QuoteResource $quoteResource
     * @param OrderResource $orderResource
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        QuoteResource $quoteResource,
        OrderResource $orderResource,
        StoreManagerInterface $storeManager
    ) {
        $this->quoteResource = $quoteResource;
        $this->orderResource = $orderResource;
        $this->storeManager = $storeManager;
    }

    /**
     * Id of the quote that reserved the reference in the store (the current store when none is given)
     *
     * @param string $reservedOrderId
     * @param int|string|null $storeId
     * @return int|null
     */
    public function getQuoteId(string $reservedOrderId, $storeId = null): ?int
    {
        if ($reservedOrderId === '') {
            return null;
        }

        $connection = $this->quoteResource->getConnection();
        $select = $connection->select()
            ->from($this->quoteResource->getMainTable(), ['entity_id'])
            ->where('reserved_order_id = ?', $reservedOrderId)
            ->where('store_id = ?', $this->resolveStoreId($storeId))
            ->order('entity_id DESC')
            ->limit(1);
        $quoteId = $connection->fetchOne($select);

        return $quoteId ? (int)$quoteId : null;
    }

    /**
     * Id of the order with the increment id in the store (the current store when none is given)
     *
     * @param string $incrementId
     * @param int|string|null $storeId
     * @return int|null
     */
    public function getOrderId(string $incrementId, $storeId = null): ?int
    {
        if ($incrementId === '') {
            return null;
        }

        $connection = $this->orderResource->getConnection();
        $select = $connection->select()
            ->from($this->orderResource->getMainTable(), ['entity_id'])
            ->where('increment_id = ?', $incrementId)
            ->where('store_id = ?', $this->resolveStoreId($storeId))
            ->limit(1);
        $orderId = $connection->fetchOne($select);

        return $orderId ? (int)$orderId : null;
    }

    /**
     * The given store, or the store of the current request
     *
     * @param int|string|null $storeId
     * @return int
     */
    private function resolveStoreId($storeId): int
    {
        return $storeId === null || $storeId === ''
            ? (int)$this->storeManager->getStore()->getId()
            : (int)$storeId;
    }
}
