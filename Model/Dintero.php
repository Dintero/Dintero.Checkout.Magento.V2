<?php

namespace Dintero\Checkout\Model;

use Dintero\Checkout\Exception\PaymentInProgressException;
use Dintero\Checkout\Helper\Config;
use Dintero\Checkout\Model\Api\Client;
use Dintero\Checkout\Model\Gateway\ResponseFactory;
use Dintero\Checkout\Model\Payment\Response;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Payment\Helper\Data;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\Method\Adapter;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\TransactionRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

/**
 * Class Dintero
 *
 * @package Dintero\Payment\Model
 */
class Dintero extends AbstractMethod
{
    /*
     * Method code
     */
    const METHOD_CODE = 'dintero';

    /**
     * Allowed difference, in minor units, between the order total and the authorized amount.
     *
     * Absorbs rounding drift between the way the order total and the individual item lines
     * are converted to minor units when the session is created.
     */
    public const AMOUNT_TOLERANCE = 1;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_isGateway = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canAuthorize = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canCapture = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canCapturePartial = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canCaptureOnce = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canRefund = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canRefundInvoicePartial = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canVoid = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canUseInternal = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canUseCheckout = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_isInitializeNeeded = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canFetchTransactionInfo = true;

    /**
     * Payment Method feature
     *
     * @var bool
     */
    protected $_canReviewPayment = false;

    /**
     * This may happen when amount is captured, but not settled
     *
     * @var bool
     */
    protected $_canCancelInvoice = true;

    /**
     * Order factory
     *
     * @var OrderFactory $orderFactory
     */
    protected $orderFactory;

    /**
     * Client
     *
     * @var Client $client
     */
    protected $client;

    /**
     * Response
     *
     * @var \Dintero\Checkout\Model\Gateway\Response $response
     */
    protected $response;

    /**
     * @var LoggerInterface $psrLogger
     */
    protected $psrLogger;

    /**
     * Adapter
     *
     * @var Adapter $adapter
     */
    protected $adapter;

    /**
     * Payment session
     *
     * @var Response $paymentSession
     */
    protected $paymentSession;

    /**
     * @var \Magento\Sales\Model\Order\Email\Sender\OrderSender $orderSender
     */
    protected $orderSender;

    /**
     * @var OrderResource $orderResource
     */
    protected $orderResource;

    /**
     * @var TransactionFactory $dbTransactionFactory
     */
    protected $dbTransactionFactory;

    /**
     * @var SalesReferenceLocator
     */
    private $salesReferenceLocator;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var string
     */
    protected $_infoBlockType = \Dintero\Checkout\Block\Info::class;

    /**
     * @var Config $config
     */
    protected $config;

    /**
     * @var TransactionRepositoryInterface $transactionManager
     */
    protected $transactionRepository;

    /**
     * @var array $failedTransactionStatuses
     */
    protected $failedTransactionStatuses = [
        Client::STATUS_FAILED,
        Client::STATUS_DECLINED,
        Client::STATUS_UNKNOWN,
        Client::STATUS_AUTHORIZATION_VOIDED,
        Client::STATUS_CANCELLED,
    ];

    /**
     * Define class dependencies
     *
     * @param Context $context
     * @param Registry $registry
     * @param ExtensionAttributesFactory $extensionFactory
     * @param AttributeValueFactory $customAttributeFactory
     * @param Data $paymentData
     * @param ScopeConfigInterface $scopeConfig
     * @param Logger $logger
     * @param OrderFactory $orderFactory
     * @param Client $client
     * @param Adapter $adapter
     * @param ResponseFactory $responseFactory
     * @param OrderSender $orderSender
     * @param OrderResource $orderResource
     * @param Config $config
     * @param TransactionRepositoryInterface $transactionRepository
     * @param TransactionFactory $dbTransactionFactory
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     * @param DirectoryHelper|null $directory
     * @param SalesReferenceLocator|null $salesReferenceLocator
     * @param LockManagerInterface|null $lockManager
     */
    public function __construct(
        Context                    $context,
        Registry                   $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory      $customAttributeFactory,
        Data                       $paymentData,
        ScopeConfigInterface       $scopeConfig,
        Logger                     $logger,
        OrderFactory               $orderFactory,
        Client                     $client,
        Adapter                    $adapter,
        ResponseFactory            $responseFactory,
        OrderSender                $orderSender,
        OrderResource              $orderResource,
        Config                     $config,
        TransactionRepositoryInterface $transactionRepository,
        TransactionFactory         $dbTransactionFactory,
        ?AbstractResource          $resource = null,
        ?AbstractDb                $resourceCollection = null,
        ?array                     $data = [],
        ?DirectoryHelper           $directory = null,
        ?SalesReferenceLocator     $salesReferenceLocator = null,
        ?LockManagerInterface      $lockManager = null
    ) {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger,
            $resource,
            $resourceCollection,
            $data,
            $directory
        );
        $this->_code = self::METHOD_CODE;
        $this->orderFactory = $orderFactory;
        $this->client = $client;
        $this->response = $responseFactory->create();
        $this->paymentSession = $responseFactory->create();
        $this->adapter = $adapter;
        $this->orderSender = $orderSender;
        $this->orderResource = $orderResource;
        $this->config = $config;
        $this->transactionRepository = $transactionRepository;
        $this->dbTransactionFactory = $dbTransactionFactory;
        $this->salesReferenceLocator = $salesReferenceLocator
            ?? ObjectManager::getInstance()->get(SalesReferenceLocator::class);
        $this->lockManager = $lockManager ?? ObjectManager::getInstance()->get(LockManagerInterface::class);
    }

    /**
     * Return response.
     *
     * @return Response
     */
    public function getResponse()
    {
        return $this->response;
    }

    /**
     * Whether the last fetched transaction definitely ended without money being authorized or captured
     *
     * @return bool
     */
    public function isTransactionFailed(): bool
    {
        return in_array($this->getResponse()->getData('status'), $this->failedTransactionStatuses, true);
    }

    /**
     * Retrieving payment session
     *
     * @return Response
     */
    public function getPaymentSession()
    {
        return $this->paymentSession;
    }

    /**
     * Set initialization requirement state
     *
     * @param bool $isInitializeNeeded
     * @return void
     */
    public function setIsInitializeNeeded($isInitializeNeeded = true)
    {
        $this->_isInitializeNeeded = (bool)$isInitializeNeeded;
    }

    /**
     * Process the transaction for the order with this increment id
     *
     * An increment id is unique per store only, so the order is looked up in the store of the request. An order of
     * another store is only used when no other order has the increment id (see SalesReferenceLocator::findOrderId).
     * Callers that already have the order use processOrderTransaction().
     *
     * @param string $merchantOrderId
     * @param string $transactionId
     * @param string $sessionId
     * @throws LocalizedException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    public function process($merchantOrderId, $transactionId, $sessionId = null)
    {
        /** @var \Magento\Sales\Model\Order $order */
        $order = $this->orderFactory->create();
        $orderId = $this->salesReferenceLocator->findOrderId((string)$merchantOrderId);
        if ($orderId) {
            $this->orderResource->load($order, $orderId);
        }

        $this->processOrderTransaction($order, $transactionId, $sessionId);
    }

    /**
     * Process the transaction for the order
     *
     * The success return and the callback can arrive at the same time, also while CreateOrder is still saving the
     * payment of a new order. They are serialized with the lock CreateOrder uses, and the given order is reloaded
     * once the lock is held, so that the second request sees the payment registered by the first one.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $transactionId
     * @param string|null $sessionId
     * @return void
     * @throws PaymentInProgressException when another request does not finish with the order in time
     * @throws LocalizedException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    public function processOrderTransaction($order, $transactionId, $sessionId = null)
    {
        // validated before locking: a request with a foreign transaction must not block the order
        $this->fetchOrderTransaction($order, $transactionId);

        $lockName = CreateOrder::LOCK_PREFIX . $order->getIncrementId();
        if (!$this->lockManager->lock($lockName, CreateOrder::LOCK_TIMEOUT)) {
            throw new PaymentInProgressException(
                __('The payment of order #%1 is being processed, please try again.', $order->getIncrementId())
            );
        }

        try {
            $this->orderResource->load($order, $order->getId());
            $this->applyOrderTransaction($order, $transactionId, $sessionId);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Process the transaction for the order when the caller already holds the lock of the order
     *
     * Not every lock backend lets a request take the same lock twice. All other callers have to use
     * processOrderTransaction().
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $transactionId
     * @param string|null $sessionId
     * @return void
     * @throws LocalizedException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    public function processLockedOrderTransaction($order, $transactionId, $sessionId = null)
    {
        $this->fetchOrderTransaction($order, $transactionId);
        $this->applyOrderTransaction($order, $transactionId, $sessionId);
    }

    /**
     * Load the transaction from Dintero into the response and check that it was made for the order
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $transactionId
     * @return void
     * @throws LocalizedException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    private function fetchOrderTransaction($order, $transactionId): void
    {
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() != $this->getCode()) {
            throw new LocalizedException(
                __("This payment didn't work out because we can\'t find this order.")
            );
        }

        $this->getResponse()->setData($this->client->getTransaction($transactionId, $order->getStoreId()));

        if (!$this->getResponse()->getId()
            || (string)$this->getResponse()->getMerchantReference() !== (string)$order->getIncrementId()
        ) {
            throw new LocalizedException(
                __('Transaction %1 does not belong to order #%2.', $transactionId, $order->getIncrementId())
            );
        }
    }

    /**
     * Apply the fetched transaction to the order (runs under the lock of the order)
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $transactionId
     * @param string|null $sessionId
     * @return void
     * @throws LocalizedException
     * @throws \Magento\Payment\Gateway\Http\ClientException
     * @throws \Magento\Payment\Gateway\Http\ConverterException
     */
    private function applyOrderTransaction($order, $transactionId, $sessionId = null): void
    {
        $payment = $order->getPayment();

        // if payment has transaction that means that it was already processed
        if ($payment->getLastTransId()) {
            if ((string)$this->getResponse()->getId() !== self::getBaseTransactionId($payment->getLastTransId())) {
                throw new LocalizedException(
                    __('Transaction %1 is not the transaction of order #%2.', $transactionId, $order->getIncrementId())
                );
            }

            $this->processTransaction($payment);
            return;
        }

        $this->assertOrderSession($order);

        // the given id can come from a URL and is only used when Dintero does not name the session
        $this->getPaymentSession()->setData(
            $this->client->getSessionInfo(
                $this->getResponse()->getSessionId() ?: $sessionId,
                $order->getStoreId()
            )
        );

        $this->logger->debug([
            'Processing order #: ' . $order->getIncrementId(),
            'Order real id: ' . $order->getId(),
        ]);

        if ($order->getId()) {
            $this->processOrder($order);
        }
    }

    /**
     * Check that the fetched transaction was paid in a Dintero session of the order
     *
     * The merchant reference alone does not bind the transaction to the order: increment ids may repeat across
     * stores that share a Dintero account. An order can have two sessions: "session_id" of the standard checkout,
     * and "id" copied from a cart that was on the express or embedded checkout before. Older payment link orders only
     * have the link, which ends with the session id. An order without any of these has nothing to compare and is
     * accepted.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return void
     * @throws PaymentInProgressException when the transaction may still hold money
     * @throws LocalizedException when the transaction failed
     */
    private function assertOrderSession($order): void
    {
        $payment = $order->getPayment();
        $orderSessionIds = array_filter([
            (string)$payment->getAdditionalInformation('session_id'),
            (string)$payment->getAdditionalInformation('id'),
        ]);

        $paymentLink = (string)$payment->getAdditionalInformation('payment_link');
        if (!$orderSessionIds && preg_match('~/([A-Z]\d+\.[A-Za-z0-9]+)/?(?:\?|$)~', $paymentLink, $matches)) {
            $orderSessionIds = [$matches[1]];
        }

        if (!$orderSessionIds
            || in_array((string)$this->getResponse()->getSessionId(), $orderSessionIds, true)
        ) {
            return;
        }

        $message = __(
            'Transaction %1 was not paid in a Dintero session of order #%2.',
            $this->getResponse()->getId(),
            $order->getIncrementId()
        );

        if ($this->isTransactionFailed()) {
            throw new LocalizedException($message);
        }

        throw new PaymentInProgressException($message);
    }

    /**
     * Processing order
     *
     * @param Order $order
     * @throws \Exception
     */
    public function processOrder($order)
    {
        $isFailed = false;
        try {
            $this->checkPaymentSession();
            $this->checkTransaction($order);
        } catch (\Exception $e) {
            //decline the order (in case of wrong response code) but don't return money to customer.
            $message = $e->getMessage();
            $this->declineOrder($order, $message, false);
            $isFailed = true;
        }

        $payment = $order->getPayment();
        $this->fillPaymentByResponse($payment);
        $payment->getMethodInstance()->setIsInitializeNeeded(false);
        $payment->getMethodInstance()->setResponseData($this->getResponse()->getData());

        // allow placing only if transaction is not pending (on hold)
        if (!$payment->getIsTransactionPending()
            && !$order->isCanceled()
            && $this->getResponse()->getStatus() !== Client::STATUS_FAILED
        ) {
            $payment->place();
        }

        if ($this->getResponse()->getStatus() === Client::STATUS_ON_HOLD) {
            $order->setStatus('dintero_pending_approval');
        }

        $dbTransaction = $this->dbTransactionFactory->create();

        if ($this->getResponse()->getStatus() === Client::STATUS_AUTHORIZED
            && $this->config->canCreateInvoice($order->getStoreId())
        ) {
            $invoice = $order->prepareInvoice()
                ->setOrder($order)
                ->setTransactionId($this->getResponse()->getId())
                ->register();
            $dbTransaction->addObject($invoice);
        }

        $this->addStatusComment($payment);
        $dbTransaction->addObject($order);
        $dbTransaction->save();

        $this->sendOrderEmail($order, !$isFailed);
    }

    /**
     * Processing authorization transaction
     *
     * @param string $transactionId
     * @param $payment
     * @return void
     * @throws \Magento\Framework\Exception\InputException
     */
    private function processAuthTransaction($transactionId, $payment)
    {
        try {
            /** @var Transaction $transaction */
            $transaction = $this->transactionRepository->getByTransactionId(
                $transactionId,
                $payment->getId(),
                $payment->getOrder()->getId()
            );

            if ($transaction->getTxnType() != Transaction::TYPE_ORDER) {
                return;
            }

            $transaction->setTxnType(Transaction::TYPE_AUTH);
            $this->transactionRepository->save($transaction);
        } catch (\Exception $e) {
            $this->_logger->error($e->getMessage());
        }
    }

    /**
     * Dintero transaction id behind a stored Magento transaction id
     *
     * Magento derives ids such as "<id>-capture" or "<id>-void" from the Dintero id for follow-up
     * transactions; Dintero ids themselves never contain "-".
     *
     * @param string $storedTransactionId
     * @return string
     */
    public static function getBaseTransactionId($storedTransactionId): string
    {
        $storedTransactionId = (string)$storedTransactionId;
        $endPosition = strpos($storedTransactionId, '-');

        return $endPosition === false ? $storedTransactionId : substr($storedTransactionId, 0, $endPosition);
    }

    /**
     * @param \Magento\Sales\Model\Order\Payment $payment
     * @return void
     */
    private function processTransaction($payment)
    {
        // Decline order for failed transaction

        if ($this->isTransactionFailed() && $payment->getOrder()->canCancel()) {
            $this->declineOrder(
                $payment->getOrder(),
                __(
                    'Transaction %1 failed with status: %2',
                    $this->response->getData('status'),
                    $this->response->getData('id')
                ),
                false
            );
        }

        $transaction = $payment->getAuthorizationTransaction();
        if ($transaction && $transaction->getTxnId() !== $payment->getLastTransId()) {
            return;
        }

        // an order created from a captured payment has no authorization and is paid already: do not count it twice
        $isPaid = !$transaction && $payment->getOrder()->getBaseTotalDue() <= 0;

        if ($this->getResponse()->getData('status') === Client::STATUS_CAPTURED && !$isPaid) {
            $payment->registerCaptureNotification($this->getResponse()->getData('amount') / 100, true);
            $payment->getOrder()->save();
        }

        if ($this->response->getData('status') === Client::STATUS_AUTHORIZED) {
            $this->processAuthTransaction($this->response->getData('id'), $payment);
        }
    }

    /**
     * Send order confirmation email
     *
     * @param \Magento\Sales\Model\Order $order
     * @throws \Exception
     */
    public function sendOrderEmail($order, $canSend = false)
    {
        // reloading order to avoid duplicate sending
        $this->orderResource->load($order, $order->getId());

        if (!$canSend || $order->getSendEmail()) {
            return;
        }

        try {
            $this->orderSender->send($order);
            $order->addStatusHistoryComment(__("Notified customer about order #%1", $order->getIncrementId()))
                ->setIsCustomerNotified(1)
                ->save();
        } catch (\Exception $e) {
            $order->addStatusHistoryComment(__("Could not send order confirmation for order #%1", $order->getIncrementId()))
                ->setIsCustomerNotified(0)
                ->save();
        }
    }

    /**
     * Validating order
     *
     * @param Order $order
     * @throws \Exception
     */
    protected function checkTransaction($order)
    {
        if (!$order->canInvoice()) {
            throw new \Exception(__('Cannot invoice the transaction'));
        }

        if (!$this->getResponse()->getId() ||
            $order->getIncrementId() !== $this->getResponse()->getMerchantReference()) {
            throw new \Exception(__('Invalid transaction or merchant reference'));
        }

        if ($this->isTransactionFailed()) {
            throw new \Exception(__(
                'Transaction %1 failed with status %2 ',
                $this->getResponse()->getId(),
                $this->getResponse()->getStatus()
            ));
        }

        $this->checkTransactionAmount($order);
    }

    /**
     * Validating that the gateway authorized the amount the order is about to be invoiced for.
     *
     * Amounts are always exchanged with Dintero in base currency minor units. The transaction
     * "amount" is the authorized total and stays constant across partial captures (those are
     * reflected in "captured_amount"), so it is safe to compare here.
     *
     * @param Order $order
     * @throws \Exception
     */
    protected function checkTransactionAmount($order)
    {
        $rawAmount = $this->getResponse()->getAmount();
        if (!is_numeric($rawAmount)) {
            throw new \Exception(__(
                'Transaction %1 amount is missing or non-numeric',
                $this->getResponse()->getId()
            ));
        }

        $expectedAmount = (int) round((float) $order->getBaseGrandTotal() * 100);
        $actualAmount = (int) round((float) $rawAmount);
        $responseCurrency = (string) $this->getResponse()->getCurrency();

        if (abs($expectedAmount - $actualAmount) > self::AMOUNT_TOLERANCE) {
            throw new \Exception(__(
                'Transaction %1 amount mismatch: expected %2, got %3 (%4)',
                $this->getResponse()->getId(),
                $expectedAmount,
                $actualAmount,
                $order->getBaseCurrencyCode()
            ));
        }

        if ($responseCurrency === ''
            || strcasecmp($responseCurrency, (string) $order->getBaseCurrencyCode()) !== 0
        ) {
            throw new \Exception(__(
                'Transaction %1 currency mismatch: expected %2, got %3',
                $this->getResponse()->getId(),
                $order->getBaseCurrencyCode(),
                $responseCurrency
            ));
        }
    }

    /**
     * Validating payment session
     *
     * @throws \Exception
     */
    protected function checkPaymentSession()
    {
        if ($this->getResponse()->getId() !== $this->getPaymentSession()->getTransactionId()) {
            throw new \Exception(__('Payment session validation failed!'));
        }
    }

    /**
     * Register order cancellation. Return money to customer if needed.
     *
     * @param Order $order
     * @param string $message
     * @param bool $voidPayment
     * @return void
     */
    public function declineOrder(Order $order, $message = '', $voidPayment = true)
    {
        try {
            $response = $this->getResponse();
            if ($voidPayment && $response->getId()) {
                $order->getPayment()
                    ->setTransactionId(null)
                    ->setParentTransactionId($response->getId())
                    ->void($response);
            }
            $order->registerCancellation($message)->save();
            $this->_eventManager->dispatch('order_cancel_after', ['order' => $order ]);
        } catch (\Exception $e) {
            $this->getPsrLogger()->critical($e);
            throw $e;
        }
    }

    /**
     * Get psr logger.
     *
     * @return \Psr\Log\LoggerInterface
     */
    private function getPsrLogger()
    {
        if (null === $this->psrLogger) {
            $this->psrLogger = ObjectManager::getInstance()
                ->get(\Psr\Log\LoggerInterface::class);
        }
        return $this->psrLogger;
    }

    /**
     * Fill payment with credit card data from response from Dintero.
     *
     * @param \Magento\Framework\DataObject $payment
     * @return void
     */
    protected function fillPaymentByResponse(\Magento\Framework\DataObject $payment)
    {
        $response = $this->getResponse();
        $payment->setTransactionId($response->getId())
            ->setParentTransactionId(null)
            ->setIsTransactionClosed(0)
            ->setIsTransactionPending($response->getStatus() === Client::STATUS_ON_HOLD);

        $payment->setAdditionalInformation('payment_product', $response->getData('payment_product_type'));
        $payment->setDinteroPaymentProduct($response->getData('payment_product_type'));
    }

    /**
     * Add status comment to history
     *
     * @param Payment $payment
     * @return $this
     */
    protected function addStatusComment(Payment $payment)
    {
        $transactionId = $this->getResponse()->getId();
        if ($payment->getIsTransactionPending()) {
            $message = 'Amount of %1 is pending approval on the gateway.<br/>'
                    . 'Transaction "%2" status is "%3".';

            $message = __(
                $message,
                $payment->getOrder()->getBaseCurrency()->formatTxt($this->getResponse()->getAmount()/100),
                $transactionId,
                $this->getResponse()->getStatus()
            );

            $payment->getOrder()->addStatusHistoryComment($message);
        }

        return $this;
    }

    /**
     * Capture amount
     *
     * @param InfoInterface $payment
     * @param float $amount
     * @return AbstractMethod|Adapter
     */
    public function capture(InfoInterface $payment, $amount)
    {
        return $this->adapter->capture($payment, $amount);
    }

    /**
     * Authorize
     *
     * @param InfoInterface $payment
     * @param float $amount
     * @return AbstractMethod|Adapter
     */
    public function authorize(InfoInterface $payment, $amount)
    {
        return $this->adapter->authorize($payment, $amount);
    }

    /**
     * Cancel
     *
     * @param InfoInterface $payment
     * @return AbstractMethod|Adapter
     */
    public function cancel(InfoInterface $payment)
    {
        return $this->adapter->void($payment);
    }

    /**
     * Refund
     *
     * @param InfoInterface $payment
     * @param float $amount
     * @return AbstractMethod|Adapter
     */
    public function refund(InfoInterface $payment, $amount)
    {
        return $this->adapter->refund($payment, $amount);
    }

    /**
     * Voiding payment
     *
     * @param InfoInterface $payment
     * @return AbstractMethod|mixed
     */
    public function void(InfoInterface $payment)
    {
        return $this->adapter->void($payment);
    }

    /**
     * Fetching transaction info
     *
     * @param InfoInterface $payment
     * @param string $transactionId
     * @return array
     */
    public function fetchTransactionInfo(InfoInterface $payment, $transactionId)
    {
        return $this->adapter->fetchTransactionInfo($payment, $transactionId);
    }
}
