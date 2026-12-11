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
     * Id of the order with the increment id in the current store, or else in the only store that has it
     *
     * For requests whose URL does not name the store of the order, e.g. payment links sent before it did. An order
     * of another store is only returned when there is nothing to choose from: no other order has the increment id,
     * and no cart of the current store has reserved it.
     *
     * @param string $incrementId
     * @return int|null
     */
    public function findOrderId(string $incrementId): ?int
    {
        if ($incrementId === '') {
            return null;
        }

        $orderId = $this->getOrderId($incrementId);
        if ($orderId || $this->getQuoteId($incrementId)) {
            return $orderId;
        }

        $connection = $this->orderResource->getConnection();
        $select = $connection->select()
            ->from(['sales' => $this->orderResource->getMainTable()], ['entity_id'])
            ->join(
                ['payment' => $this->orderResource->getTable('sales_order_payment')],
                'payment.parent_id = sales.entity_id',
                ['method']
            )
            ->where('sales.increment_id = ?', $incrementId)
            ->limit(2);
        $orders = $connection->fetchPairs($select);

        return count($orders) === 1 && current($orders) === Dintero::METHOD_CODE ? (int)key($orders) : null;
    }

    /**
     * Whether a payment made for the reference belongs to a cart or an order of another store
     *
     * The same reference alone proves nothing, increment ids may repeat across stores. The payment belongs to a cart
     * that is on its Dintero session, or to a Dintero order still without a transaction that was sent to this session.
     * Orders without a stored session (e.g. older admin payment links) are matched by the reference only.
     *
     * @param string $reference
     * @param string $sessionId session of the transaction as returned by the Dintero API
     * @param int|string|null $storeId the store to leave out; null means the current store
     * @return bool
     */
    public function isUsedInAnotherStore(string $reference, string $sessionId, $storeId = null): bool
    {
        if ($reference === '') {
            return false;
        }

        $storeId = $this->resolveStoreId($storeId);

        if ($sessionId !== '') {
            $connection = $this->quoteResource->getConnection();
            $select = $connection->select()
                ->from(['sales' => $this->quoteResource->getMainTable()], [])
                ->join(
                    ['payment' => $this->quoteResource->getTable('quote_payment')],
                    'payment.quote_id = sales.entity_id',
                    ['additional_information']
                )
                ->where('sales.reserved_order_id = ?', $reference)
                ->where('sales.store_id != ?', $storeId);
            foreach ($connection->fetchCol($select) as $additionalInformation) {
                if ($this->extractValue($additionalInformation, 'id') === $sessionId) {
                    return true;
                }
            }
        }

        $connection = $this->orderResource->getConnection();
        $select = $connection->select()
            ->from(['sales' => $this->orderResource->getMainTable()], [])
            ->join(
                ['payment' => $this->orderResource->getTable('sales_order_payment')],
                'payment.parent_id = sales.entity_id',
                ['additional_information']
            )
            ->where('sales.increment_id = ?', $reference)
            ->where('sales.store_id != ?', $storeId)
            ->where('payment.method = ?', Dintero::METHOD_CODE)
            ->where('payment.last_trans_id IS NULL OR payment.last_trans_id = ?', '');
        foreach ($connection->fetchCol($select) as $additionalInformation) {
            $orderSessionId = $this->extractValue($additionalInformation, 'session_id');
            if ($orderSessionId === '' || $orderSessionId === $sessionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a value from the JSON Magento stores as additional information of a payment
     *
     * @param string|null $additionalInformation
     * @param string $key
     * @return string empty when there is none
     */
    private function extractValue($additionalInformation, string $key): string
    {
        $data = json_decode((string)$additionalInformation, true);
        $value = is_array($data) ? ($data[$key] ?? '') : '';

        return is_scalar($value) ? (string)$value : '';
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
