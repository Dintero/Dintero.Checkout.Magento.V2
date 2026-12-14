<?php

namespace Dintero\Checkout\Model;

use Dintero\Checkout\Helper\Config;
use Dintero\Checkout\Model\Api\Client;
use Dintero\Checkout\Model\Payment\TransactionStatusResolver;
use Magento\Framework\DB\Transaction;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote;
use Magento\Sales\Api\InvoiceManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Framework\Registry;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\CacheInterface;
use Dintero\Checkout\Exception\PaymentInProgressException;
use Dintero\Checkout\Exception\PaymentReleasedException;

class CreateOrder
{
    /**
     * Prefix of the lock, followed by the merchant reference, that serializes everything that creates an order
     * from a Dintero transaction or applies one to an order (see Dintero::processOrderTransaction)
     */
    public const LOCK_PREFIX = 'dintero_create_order_';

    /**
     * Seconds to wait for a concurrent request working on the same order
     */
    public const LOCK_TIMEOUT = 15;

    /**
     * Seconds during which a payment without order is not reported to the admin again
     */
    private const ALERT_TTL = 604800;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var SalesReferenceLocator
     */
    private $salesReferenceLocator;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var OrderFactory
     */
    private $orderFactory;

    /**
     * @var NotifierInterface
     */
    private $notifier;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var Client $apiClient
     */
    private $apiClient;

    /**
     * @var CartManagementInterface $cartManagement
     */
    private $cartManagement;

    /**
     * @var Quote $quoteResource
     */
    private $quoteResource;

    /**
     * @var QuoteFactory $quoteFactory
     */
    private $quoteFactory;

    /**
     * @var AddressMapperFactory $addressMapperFactory
     */
    private $addressMapperFactory;

    /**
     * @var Registry $registry
     */
    private $registry;

    /**
     * @var InvoiceRepositoryInterface $invoiceRepository
     */
    private $invoiceRepository;

    /**
     * @var CustomerRepositoryInterface $customerRepository
     */
    private $customerRepository;

    /**
     * @var Config $configHelper
     */
    private $configHelper;

    /**
     * @var Builder $transactionBuilder
     */
    private $transactionBuilder;

    /**
     * @var TransactionStatusResolver $transactionStatusResolver
     */
    private $transactionStatusResolver;

    /**
     * @var ObjectManagerInterface $objectManager
     */
    private $objectManager;

    /**
     * @var InvoiceManagementInterface $invoiceManagement
     */
    private $invoiceManagement;

    /**
     * @var OrderRepositoryInterface $orderRepository
     */
    protected $orderRepository;

    /**
     * @var DinteroFactory $paymentMethodFactory
     */
    protected $paymentMethodFactory;

    /**
     * @var TransactionFactory $dinteroTransactionFactory
     */
    protected $dinteroTransactionFactory;

    /**
     * Define class dependencies
     *
     * @param Client $apiClient
     * @param CartManagementInterface $cartManagement
     * @param Quote $quoteResource
     * @param QuoteFactory $quoteFactory
     * @param AddressMapperFactory $addressMapperFactory
     * @param Registry $registry
     * @param CustomerRepositoryInterface $customerRepository
     * @param InvoiceRepositoryInterface $invoiceRepository
     * @param Config $config
     * @param Builder $transactionBuilder
     * @param TransactionStatusResolver $transactionStatusResolver
     * @param InvoiceManagementInterface $invoiceManagement
     * @param ObjectManagerInterface $objectManager
     * @param OrderRepositoryInterface $orderRepository
     * @param DinteroFactory $paymentMethodFactory
     * @param TransactionFactory $dinteroTransactionFactory
     * @param LockManagerInterface|null $lockManager
     * @param OrderFactory|null $orderFactory
     * @param NotifierInterface|null $notifier
     * @param LoggerInterface|null $logger
     * @param CacheInterface|null $cache
     * @param SalesReferenceLocator|null $salesReferenceLocator
     */
    public function __construct(
        Client $apiClient,
        CartManagementInterface $cartManagement,
        Quote $quoteResource,
        QuoteFactory $quoteFactory,
        AddressMapperFactory $addressMapperFactory,
        Registry $registry,
        CustomerRepositoryInterface $customerRepository,
        InvoiceRepositoryInterface $invoiceRepository,
        Config $config,
        Builder $transactionBuilder,
        TransactionStatusResolver $transactionStatusResolver,
        InvoiceManagementInterface $invoiceManagement,
        ObjectManagerInterface $objectManager,
        OrderRepositoryInterface $orderRepository,
        DinteroFactory $paymentMethodFactory,
        TransactionFactory $dinteroTransactionFactory,
        ?LockManagerInterface $lockManager = null,
        ?OrderFactory $orderFactory = null,
        ?NotifierInterface $notifier = null,
        ?LoggerInterface $logger = null,
        ?CacheInterface $cache = null,
        ?SalesReferenceLocator $salesReferenceLocator = null
    ) {
        $this->cache = $cache ?? ObjectManager::getInstance()->get(CacheInterface::class);
        $this->salesReferenceLocator = $salesReferenceLocator
            ?? ObjectManager::getInstance()->get(SalesReferenceLocator::class);
        $this->lockManager = $lockManager ?? ObjectManager::getInstance()->get(LockManagerInterface::class);
        $this->orderFactory = $orderFactory ?? ObjectManager::getInstance()->get(OrderFactory::class);
        $this->notifier = $notifier ?? ObjectManager::getInstance()->get(NotifierInterface::class);
        $this->logger = $logger ?? ObjectManager::getInstance()->get(LoggerInterface::class);
        $this->apiClient = $apiClient;
        $this->cartManagement = $cartManagement;
        $this->quoteFactory = $quoteFactory;
        $this->quoteResource = $quoteResource;
        $this->addressMapperFactory = $addressMapperFactory;
        $this->configHelper = $config;
        $this->registry = $registry;
        $this->customerRepository = $customerRepository;
        $this->invoiceRepository = $invoiceRepository;
        $this->transactionBuilder = $transactionBuilder;
        $this->transactionStatusResolver = $transactionStatusResolver;
        $this->objectManager = $objectManager;
        $this->invoiceManagement = $invoiceManagement;
        $this->orderRepository = $orderRepository;
        $this->paymentMethodFactory = $paymentMethodFactory;
        $this->dinteroTransactionFactory = $dinteroTransactionFactory;
    }

    /**
     * Check and process invoice if allowed
     *
     * @param \Magento\Sales\Model\Order $order
     * @param $transaction
     * @return void
     * @throws \Exception
     */
    private function processInvoice($order, $transaction)
    {
        // register offline capture if transaction is closed already
        if ($transaction->getIsClosed()) {
            $order->getPayment()->registerCaptureNotification($order->getGrandTotal(), true);
            $order->save();
            return;
        }

        /** @var Invoice $invoice */
        $invoice = $order->prepareInvoice()
            ->setOrder($order)
            ->setTransactionId($transaction->getId())
            ->register();

        $this->invoiceRepository->save($invoice);

        if ($invoice->canCapture() && $this->configHelper->isAutocaptureEnabled() && !$transaction->getIsClosed()) {
            $this->triggerCapture($invoice);
        }

        $this->objectManager->create(Transaction::class)
            ->addObject($invoice)
            ->addObject($invoice->getOrder())
            ->save();
    }

    /**
     * Create the order for a Dintero transaction from the given quote (the shopper's return)
     *
     * The quote is the visitor's own session quote and must be the quote the transaction was made for.
     * Another quote is never swapped in by the transaction's reference: that would hand another shopper's
     * cart and order to whoever holds the transaction id.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param string $transactionId
     * @return \Magento\Sales\Api\Data\OrderInterface
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws \Magento\Framework\Exception\AlreadyExistsException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    public function createFromTransaction($quote, $transactionId)
    {
        $transactionData = $this->fetchTransaction($transactionId, $quote->getStoreId());

        if (!$quote->getId()
            || (string)$quote->getReservedOrderId() !== (string)$transactionData['merchant_reference']
        ) {
            /** @var \Dintero\Checkout\Model\Transaction $dinteroTransaction */
            $dinteroTransaction = $this->dinteroTransactionFactory->create()->setData($transactionData);
            if ($dinteroTransaction->isCancelled() || $dinteroTransaction->isFailed()) {
                throw new \Dintero\Checkout\Exception\PaymentException((string)__(
                    'Transaction %1 does not belong to the current quote and has status %2.',
                    $transactionId,
                    $dinteroTransaction->getStatus()
                ));
            }

            /*
             * This browser just does not hold the cart (lost session, return in another browser). That says nothing
             * about the payment, so it is never released here: the callback creates the order or releases it.
             */
            throw new PaymentInProgressException(__(
                'Transaction %1 does not belong to the current quote.',
                $transactionId
            ));
        }

        return $this->createForTransaction($quote, $transactionId, $transactionData);
    }

    /**
     * Create the order for a Dintero transaction from the quote the transaction names (Dintero callbacks)
     *
     * The quote is resolved from the transaction's own merchant_reference as returned by the Dintero API, never
     * from the request. It may turn out to be inactive or gone; such payments are released or turned into a
     * held order for review instead of failing the callback forever.
     *
     * @param string $transactionId
     * @param int|string|null $storeId scope of the Dintero credentials; null means the current store
     * @return \Magento\Sales\Api\Data\OrderInterface
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws \Magento\Framework\Exception\AlreadyExistsException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    public function createFromTransactionReference($transactionId, $storeId = null)
    {
        $transactionData = $this->fetchTransaction($transactionId, $storeId);
        // an increment id is unique per store only: the cart is looked up in the store the callback came for
        $quote = $this->loadQuoteByReservedOrderId((string)$transactionData['merchant_reference'], $storeId);

        try {
            return $this->createForTransaction($quote, $transactionId, $transactionData, $storeId);
        } catch (\Dintero\Checkout\Exception\PaymentException
            | \Dintero\Checkout\Exception\PaymentCancelException
            | PaymentInProgressException $e
        ) {
            // the payment is decided, or another request is deciding it
            throw $e;
        } catch (\Exception $e) {
            $this->alertOrderCreationFailed($transactionData, $e);
            throw $e;
        }
    }

    /**
     * Tell the admin that a paid transaction, confirmed by Dintero, could not be turned into an order
     *
     * @param array $transactionData
     * @param \Exception $exception
     * @return void
     */
    private function alertOrderCreationFailed(array $transactionData, \Exception $exception): void
    {
        $paidStatuses = [
            Client::STATUS_AUTHORIZED,
            Client::STATUS_CAPTURED,
            Client::STATUS_PARTIALLY_CAPTURED,
            Client::STATUS_ON_HOLD,
        ];
        if (!in_array($transactionData['status'] ?? null, $paidStatuses, true)) {
            return;
        }

        $transactionId = (string)$transactionData['id'];
        $this->alertOnce(
            'dintero_order_failed_' . sha1($transactionId),
            (string)__('Dintero payment %1 could not be turned into an order', $transactionId),
            (string)__(
                'Creating the order for Dintero transaction %1 (reference %2, status %3) failed: %4 '
                . 'Dintero retries automatically. If the problem persists, check that no order exists for this '
                . 'transaction before you void or refund it in the Dintero backoffice.',
                $transactionId,
                (string)$transactionData['merchant_reference'],
                (string)$transactionData['status'],
                $exception->getMessage()
            )
        );
    }

    /**
     * Notify the admin once per key: callbacks are retried
     *
     * @param string $key
     * @param string $title
     * @param string $description
     * @return void
     */
    private function alertOnce(string $key, string $title, string $description): void
    {
        if ($this->cache->load($key)) {
            return;
        }

        $this->notifier->addMajor($title, $description);
        $this->cache->save('1', $key, [], self::ALERT_TTL);
    }

    /**
     * Fetch the transaction from Dintero; it must exist and name the reference it was made for
     *
     * @param string $transactionId
     * @param int|string|null $storeId
     * @return array
     * @throws \Exception
     */
    private function fetchTransaction($transactionId, $storeId): array
    {
        $transactionData = $this->apiClient->getTransaction($transactionId, $storeId);
        if (!is_array($transactionData) || isset($transactionData['error'])) {
            throw new \Exception(__('Transaction is invalid'));
        }

        if (empty($transactionData['id']) || (string)($transactionData['merchant_reference'] ?? '') === '') {
            throw new LocalizedException(__('Transaction %1 is invalid.', $transactionId));
        }

        return $transactionData;
    }

    /**
     * Create the order for the transaction from the quote it was made for (empty quote when it no longer exists)
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param string $transactionId
     * @param array $transactionData
     * @param int|string|null $fallbackStoreId store scope for Dintero calls when the quote no longer exists
     * @return \Magento\Sales\Api\Data\OrderInterface
     * @throws \Exception
     */
    private function createForTransaction($quote, $transactionId, array $transactionData, $fallbackStoreId = null)
    {
        $merchantReference = (string)$transactionData['merchant_reference'];

        /** @var \Dintero\Checkout\Model\Transaction $dinteroTransaction */
        $dinteroTransaction = $this->dinteroTransactionFactory->create()->setData($transactionData);
        $storeId = $quote->getId() ? $quote->getStoreId() : $fallbackStoreId;

        /*
         * The success return and the Dintero callback can arrive at the same time for the same payment.
         * Serialize them per reference so exactly one order is created and the other request gets that order.
         */
        $lockName = self::LOCK_PREFIX . $merchantReference;
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new PaymentInProgressException(
                __('Order %1 is being created, please try again.', $merchantReference)
            );
        }

        try {
            $existingOrder = $this->loadOrderByIncrementId($merchantReference, $storeId);
            if ($existingOrder->getId()) {
                $existingTransId = (string)($existingOrder->getPayment()
                    ? $existingOrder->getPayment()->getLastTransId()
                    : '');

                if (Dintero::getBaseTransactionId($existingTransId) === (string)$transactionData['id']) {
                    return $this->orderRepository->get($existingOrder->getId());
                }

                if ($existingTransId !== '') {
                    if ($dinteroTransaction->isCancelled() || $dinteroTransaction->isFailed()) {
                        throw new \Dintero\Checkout\Exception\PaymentException((string)__(
                            'Transaction %1 for already paid order %2 has status %3.',
                            $transactionId,
                            $merchantReference,
                            $dinteroTransaction->getStatus()
                        ));
                    }

                    // a second payment for a reference that is already paid by another transaction
                    $this->releaseUnmatchedPayment(
                        $dinteroTransaction,
                        $storeId,
                        sprintf('order %s is already paid by transaction %s', $merchantReference, $existingTransId)
                    );
                }

                // the order exists without a Dintero transaction yet (redirect flow): not ours to decide here
                throw new LocalizedException(__(
                    'Order %1 already exists for another transaction than %2.',
                    $merchantReference,
                    $transactionId
                ));
            }

            // a transaction that already backs another order is a replay: refuse, never release it
            $this->assertTransactionNotUsed((string)$transactionData['id']);

            if ($dinteroTransaction->isCancelled()) {
                // a cancelled payment ends its Dintero session: the cart has to start a new one
                if ($quote->getId() && $this->isQuoteOnTransactionSession($quote, $transactionData)) {
                    $quote->getPayment()->unsAdditionalInformation('id');
                    $this->quoteResource->save($quote);
                }

                throw new \Dintero\Checkout\Exception\PaymentCancelException((string)__(
                    'Cannot create order from transactions %1. Transaction status: %2',
                    $dinteroTransaction->getId(),
                    $dinteroTransaction->getStatus()
                ));
            }

            if ($dinteroTransaction->isFailed()) {
                throw new \Dintero\Checkout\Exception\PaymentException((string)__(
                    'Cannot create order from transactions %1. Transaction status: %2',
                    $dinteroTransaction->getId(),
                    $dinteroTransaction->getStatus()
                ));
            }

            // the cart is gone (merged into the customer's cart on login, cleaned up) or empty: nothing to order
            if (!$quote->getId() || !$quote->getAllVisibleItems()) {
                $this->releaseUnmatchedPayment(
                    $dinteroTransaction,
                    $storeId,
                    sprintf('cart %s no longer exists or has no items', $merchantReference)
                );
            }

            if (!$this->isQuoteOnTransactionSession($quote, $transactionData)) {
                $this->releaseUnmatchedPayment(
                    $dinteroTransaction,
                    $storeId,
                    sprintf(
                        'cart %s is on another Dintero session than %s',
                        $merchantReference,
                        (string)($transactionData['session_id'] ?? 'n/a')
                    )
                );
            }

            /*
             * In core an inactive cart that still has items has been merged into another live cart
             * (QuoteManagement::assignCustomer, GraphQL mergeCarts). The customer paid, so the order is created,
             * but held for review because the same goods may be ordered again from the live cart.
             */
            $forReview = !$this->isQuoteActive((int)$quote->getId());

            return $this->submitFromTransaction($quote, $transactionId, $transactionData, $forReview);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Convert the validated quote into an order for the transaction (runs under the per-reference lock)
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param string $transactionId
     * @param array $transactionData
     * @param bool $forReview the quote is inactive: create the order on hold, never invoice an authorization
     * @return \Magento\Sales\Api\Data\OrderInterface
     * @throws \Exception
     */
    private function submitFromTransaction($quote, $transactionId, array $transactionData, bool $forReview = false)
    {
        /** @var \Dintero\Checkout\Model\Transaction $dinteroTransaction */
        $dinteroTransaction = $this->dinteroTransactionFactory->create()->setData($transactionData);

        // populating billing address with data from dintero
        $this->addressMapperFactory
            ->create(['address' => $quote->getBillingAddress(), 'dataObject' => $dinteroTransaction])
            ->map();

        if (!$quote->isVirtual() && $dinteroTransaction->getShippingAddress()) {
            // populating shipping address data from dintero
            $this->addressMapperFactory
                ->create(['address' => $quote->getShippingAddress(), 'dataObject' => $dinteroTransaction])
                ->map();
        }

        if (!$forReview
            && $quote->getShippingAddress()->getId()
            && $dinteroTransaction->getData('shipping_option/id')
        ) {
            $quote->getShippingAddress()->setShippingMethod($dinteroTransaction->getData('shipping_option/id'));
        }

        if (!$quote->getCustomerEmail()) {
            $quote->setCustomerEmail(
                $quote->getBillingAddress()->getEmail() ?? $quote->getShippingAddress()->getEmail()
            );
        }

        $quote->getPayment()->setMethod(Dintero::METHOD_CODE);
        $this->updateCustomerInfo($quote);
        if (!$forReview) {
            $quote->collectTotals();
        }
        /*
         * An inactive quote keeps the totals it had when it was paid; recollecting them now could apply
         * expired price rules or coupons and void a payment that was correct.
         */
        $this->assertTransactionCoversQuote($quote, $dinteroTransaction);
        $this->quoteResource->save($quote);

        /** @var Order $order */
        $order = $this->cartManagement->submit($quote);

        $paymentObject = $order->getPayment();
        $paymentObject->setCcTransId($dinteroTransaction->getId())
            ->setLastTransId($dinteroTransaction->getId())
            ->setAdditionalInformation('payment_product', $dinteroTransaction->getData('payment_product_type'))
            ->setDinteroPaymentProduct($dinteroTransaction->getData('payment_product_type'));
        $paymentObject->save();
        $transaction = $this->transactionBuilder->setPayment($paymentObject)
            ->setOrder($order)
            ->setTransactionId($dinteroTransaction->getId())
            ->build($this->transactionStatusResolver->resolve($dinteroTransaction->getStatus()));

        $transaction->setIsClosed($dinteroTransaction->getStatus() == Client::STATUS_CAPTURED)->save();

        // for review only money Dintero already captured is booked; an authorization waits for the admin
        if ($this->canInvoice($order, $dinteroTransaction)
            && (!$forReview || $dinteroTransaction->getStatus() == Client::STATUS_CAPTURED)
        ) {
            $this->processInvoice($order, $transaction);
        }

        /** @var \Dintero\Checkout\Model\Dintero $paymentMethodInstance */
        $paymentMethodInstance = $this->paymentMethodFactory->create();

        if ($dinteroTransaction->getStatus() == Client::STATUS_ON_HOLD) {
            // createForTransaction() already holds the lock of this order
            $paymentMethodInstance->processLockedOrderTransaction(
                $this->orderFactory->create()->load($order->getId()),
                $transactionId
            );
        } else {
            $paymentMethodInstance->sendOrderEmail($order, !$order->getEmailSent());
        }

        if ($forReview) {
            $this->holdForReview((int)$order->getId(), (string)$quote->getId(), (string)$dinteroTransaction->getId());
        }

        return $this->orderRepository->get($order->getId());
    }

    /**
     * Put an order created from an inactive (most likely merged) cart on hold and tell the admin why
     *
     * @param int $orderId
     * @param string $quoteId
     * @param string $transactionId
     * @return void
     */
    private function holdForReview(int $orderId, string $quoteId, string $transactionId): void
    {
        $comment = (string)__(
            'Created from inactive cart %1 for Dintero transaction %2. The cart was probably merged into another '
            . 'cart of this customer: check for a duplicate order before shipping, then release the hold or '
            . 'cancel the order.',
            $quoteId,
            $transactionId
        );

        /** @var Order $order */
        $order = $this->orderRepository->get($orderId);
        if ($order->canHold()) {
            $order->hold();
        }
        $order->addCommentToStatusHistory($comment);
        $this->orderRepository->save($order);

        $this->logger->warning(sprintf('Dintero order %s held for review: %s', $order->getIncrementId(), $comment));
        $this->notifier->addMajor(
            (string)__('Dintero order %1 is on hold for review', $order->getIncrementId()),
            $comment
        );
    }

    /**
     * The quote may have changed after the Dintero session was paid (e.g. items added in another tab),
     * so the order must not be created, invoiced or captured for more than Dintero actually authorized.
     * Amounts are exchanged with Dintero in base currency minor units (see Client::initSession/initCheckout).
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \Magento\Framework\DataObject $dinteroTransaction
     * @throws LocalizedException
     */
    private function assertTransactionCoversQuote(
        \Magento\Quote\Model\Quote $quote,
        \Magento\Framework\DataObject $dinteroTransaction
    ): void {
        $rawAmount = $dinteroTransaction->getData('amount');
        $expectedAmount = (int)round((float)$quote->getBaseGrandTotal() * 100);
        $currency = (string)$dinteroTransaction->getData('currency');

        if (!is_numeric($rawAmount)
            || abs($expectedAmount - (int)round((float)$rawAmount)) > Dintero::AMOUNT_TOLERANCE
            || strcasecmp($currency, (string)$quote->getBaseCurrencyCode()) !== 0
        ) {
            $this->releaseUnmatchedPayment(
                $dinteroTransaction,
                $quote->getStoreId(),
                sprintf(
                    'the total of cart %s is %d %s',
                    $quote->getReservedOrderId(),
                    $expectedAmount,
                    $quote->getBaseCurrencyCode()
                )
            );
        }
    }

    /**
     * Release a payment for which no order will be created.
     *
     * Voids an uncaptured authorization at Dintero, and asks an admin to refund anything that was
     * already captured (refunds are never automatic).
     *
     * A payment of another store's cart or order is refused instead: the callback URL names the store and can be
     * called by anyone, so a call for the wrong store must not void a valid payment.
     *
     * Otherwise always ends with PaymentReleasedException, which every caller treats as handled (no callback retry).
     *
     * @param \Magento\Framework\DataObject $dinteroTransaction
     * @param int|string|null $storeId
     * @param string $reason why no order is created
     * @return void
     * @throws PaymentReleasedException
     * @throws PaymentInProgressException when the payment belongs to another store
     */
    private function releaseUnmatchedPayment(
        \Magento\Framework\DataObject $dinteroTransaction,
        $storeId,
        string $reason
    ): void {
        $transactionId = (string)$dinteroTransaction->getId();
        $merchantReference = (string)$dinteroTransaction->getData('merchant_reference');
        if ($this->salesReferenceLocator->isUsedInAnotherStore(
            $merchantReference,
            (string)$dinteroTransaction->getData('session_id'),
            $storeId
        )) {
            $this->logger->warning(sprintf(
                'Dintero transaction %s (reference %s) belongs to another store and was not released: %s.',
                $transactionId,
                $merchantReference,
                $reason
            ));
            throw new PaymentInProgressException(
                __('Transaction %1 belongs to a cart or order of another store.', $transactionId)
            );
        }

        $status = (string)$dinteroTransaction->getStatus();
        $email = (string)($dinteroTransaction->getData('billing_address/email')
            ?: $dinteroTransaction->getData('shipping_address/email'));
        $details = sprintf(
            'Dintero transaction %s (reference %s, status %s, amount %s %s, customer %s) has no order: %s.',
            $transactionId,
            $merchantReference,
            $status,
            is_scalar($dinteroTransaction->getData('amount')) ? $dinteroTransaction->getData('amount') : 'n/a',
            (string)$dinteroTransaction->getData('currency'),
            $email !== '' ? $email : 'unknown',
            $reason
        );

        $voided = false;
        if ($status === Client::STATUS_AUTHORIZED) {
            try {
                $response = $this->apiClient->voidTransaction($transactionId, $storeId);
                if (is_array($response) && isset($response['error'])) {
                    throw new LocalizedException(__('Void refused: %1', json_encode($response['error'])));
                }
                $voided = true;
                $this->logger->critical($details . ' The authorization was voided.');
            } catch (\Exception $e) {
                $details .= ' Voiding the authorization failed: ' . $e->getMessage() . '.';
            }
        }

        // CAPTURED, PARTIALLY_CAPTURED and ON_HOLD (risk review) are never released automatically
        if (!$voided) {
            $this->logger->critical($details . ' Manual action needed.');
            $this->alertOnce(
                'dintero_orphan_' . sha1($transactionId),
                (string)__('Dintero payment %1 has no order', $transactionId),
                $details . ' Void or refund it in the Dintero backoffice and contact the customer.'
            );
        }

        throw new PaymentReleasedException((string)__(
            'No order was created for Dintero transaction %1: %2.',
            $transactionId,
            $reason
        ));
    }

    /**
     * Whether the quote is still on the Dintero session the transaction was paid in
     *
     * A quote without a stored session id has nothing to bind against and is accepted; the other checks
     * (reference, amount, single use) still apply. A stored id must equal the transaction's session_id
     * as returned by the Dintero API.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param array $transactionData
     * @return bool
     */
    private function isQuoteOnTransactionSession($quote, array $transactionData): bool
    {
        $quoteSessionId = (string)$quote->getPayment()->getAdditionalInformation('id');
        if ($quoteSessionId === '') {
            return true;
        }

        return $quoteSessionId === (string)($transactionData['session_id'] ?? '');
    }

    /**
     * Load the store's quote by the reference the transaction was made for (fresh instance; empty when none exists)
     *
     * @param string $reservedOrderId
     * @param int|string|null $storeId null means the current store
     * @return \Magento\Quote\Model\Quote
     */
    private function loadQuoteByReservedOrderId(string $reservedOrderId, $storeId = null)
    {
        $quote = $this->quoteFactory->create();
        $quoteId = $this->salesReferenceLocator->getQuoteId($reservedOrderId, $storeId);
        if ($quoteId) {
            $this->quoteResource->load($quote, $quoteId);
        }

        return $quote;
    }

    /**
     * Load the store's order by increment id (fresh instance; empty when none exists)
     *
     * @param string $incrementId
     * @param int|string|null $storeId null means the current store
     * @return Order
     */
    private function loadOrderByIncrementId(string $incrementId, $storeId = null)
    {
        /** @var Order $order */
        $order = $this->orderFactory->create();
        $orderId = $this->salesReferenceLocator->getOrderId($incrementId, $storeId);
        if ($orderId) {
            $order->load($orderId);
        }

        return $order;
    }

    /**
     * A Dintero transaction may back exactly one order
     *
     * @param string $transactionId
     * @return void
     * @throws LocalizedException
     */
    private function assertTransactionNotUsed(string $transactionId): void
    {
        $connection = $this->quoteResource->getConnection();
        $select = $connection->select()
            ->from($this->quoteResource->getTable('sales_order_payment'), ['entity_id'])
            ->where('last_trans_id = ?', $transactionId)
            ->orWhere('last_trans_id LIKE ?', addcslashes($transactionId, '\\%_') . '-%')
            ->orWhere('cc_trans_id = ?', $transactionId)
            ->limit(1);

        if ($connection->fetchOne($select)) {
            throw new LocalizedException(__('Transaction %1 is already used by another order.', $transactionId));
        }
    }

    /**
     * Read the quote's active flag from the database; the quote object passed in may be stale
     *
     * @param int $quoteId
     * @return bool
     */
    private function isQuoteActive(int $quoteId): bool
    {
        $connection = $this->quoteResource->getConnection();
        $select = $connection->select()
            ->from($this->quoteResource->getMainTable(), ['is_active'])
            ->where($this->quoteResource->getIdFieldName() . ' = ?', $quoteId);

        return (bool)$connection->fetchOne($select);
    }

    /**
     * @param \Magento\Quote\Model\Quote $quote
     * @throws LocalizedException
     */
    protected function updateCustomerInfo(\Magento\Quote\Model\Quote $quote)
    {
        $billingAddress = $quote->getBillingAddress();
        $shippingAddress = $quote->getShippingAddress();
        if ($billingAddress && $shippingAddress) {
            if (!$billingAddress->getFirstname() && $shippingAddress->getFirstname()) {
                $billingAddress->setFirstname($shippingAddress->getFirstname());
            }

            if (!$billingAddress->getLastname() && $shippingAddress->getLastname()) {
                $billingAddress->setLastname($shippingAddress->getLastname());
            }
        }

        if ($billingAddress) {
            $quote->setCustomerFirstname($billingAddress->getFirstname());
            $quote->setCustomerLastname($billingAddress->getLastname());
        }

        try {
            $customer = $this->customerRepository->get($quote->getCustomerEmail());
            $quote->updateCustomerData($customer);
        } catch (NoSuchEntityException $e) {
            $quote->setCustomerIsGuest(true);
        }
    }

    /**
     * @param Invoice $invoice
     * @throws \Exception
     */
    private function triggerCapture(Invoice $invoice)
    {
        /** @var \Magento\Sales\Model\Order\Invoice $invoice */
        $invoice = $this->invoiceRepository->get($invoice->getEntityId());
        $this->registry->register('current_invoice', $invoice);
        $this->invoiceManagement->setCapture($invoice->getEntityId());
        $invoice->getOrder()->setIsInProcess(true);
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @param \Magento\Framework\DataObject $dinteroTransaction
     * @return bool
     */
    private function canInvoice($order, $dinteroTransaction)
    {
        if (!$order->canInvoice()) {
            return false;
        }

        if ($dinteroTransaction->getStatus() == Client::STATUS_AUTHORIZED
            && (!$this->configHelper->canCreateInvoice() && !$this->configHelper->isAutocaptureEnabled())
        ) {
            return false;
        }

        return $dinteroTransaction->getStatus() != Client::STATUS_ON_HOLD;
    }
}
