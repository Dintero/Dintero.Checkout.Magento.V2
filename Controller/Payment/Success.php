<?php

namespace Dintero\Checkout\Controller\Payment;

use Dintero\Checkout\Model\Api\Client;
use Dintero\Checkout\Model\CreateOrder;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\OrderFactory;
use Dintero\Checkout\Model\DinteroFactory;
use Dintero\Checkout\Model\SalesReferenceLocator;
use Magento\Framework\App\ObjectManager;
use Psr\Log\LoggerInterface;

/**
 * Class Success
 *
 * @package Dintero\Checkout\Controller\Payment
 */
class Success extends Action
{
    /**
     * Order factory
     *
     * @var OrderFactory $orderFactory
     */
    protected $orderFactory;

    /**
     * @var Session $checkoutSession
     */
    protected $checkoutSession;

    /**
     * @var QuoteFactory $quoteFactory
     */
    protected $quoteFactory;

    /**
     * @var CreateOrder $createOrder
     */
    protected $createOrder;

    /**
     * @var DinteroFactory $paymentMethodFactory
     */
    private $paymentMethodFactory;

    /**
     * @var Client $client
     */
    private $client;

    /**
     * @var LoggerInterface $logger
     */
    protected $logger;

    /**
     * @var SalesReferenceLocator
     */
    private $salesReferenceLocator;

    /**
     * @param Context $context
     * @param OrderFactory $orderFactory
     * @param Session $checkoutSession
     * @param QuoteFactory $quoteFactory
     * @param CreateOrder $createOrder
     * @param DinteroFactory $paymentMethodFactory
     * @param Client $client
     * @param LoggerInterface $logger
     * @param SalesReferenceLocator|null $salesReferenceLocator
     */
    public function __construct(
        Context $context,
        OrderFactory $orderFactory,
        Session $checkoutSession,
        QuoteFactory $quoteFactory,
        CreateOrder $createOrder,
        DinteroFactory $paymentMethodFactory,
        Client $client,
        LoggerInterface $logger,
        ?SalesReferenceLocator $salesReferenceLocator = null
    ) {
        parent::__construct($context);
        $this->orderFactory = $orderFactory;
        $this->checkoutSession = $checkoutSession;
        $this->quoteFactory = $quoteFactory;
        $this->createOrder = $createOrder;
        $this->paymentMethodFactory = $paymentMethodFactory;
        $this->client = $client;
        $this->logger = $logger;
        $this->salesReferenceLocator = $salesReferenceLocator
            ?? ObjectManager::getInstance()->get(SalesReferenceLocator::class);
    }

    /**
     * Processing response
     *
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        $result = $this->resultRedirectFactory->create();

        // an increment id is unique per store only: the shopper's store goes first, another one has to be unambiguous
        $merchantReference = $this->getRequest()->getParam('merchant_reference');
        /** @var \Magento\Sales\Model\Order $order */
        $order = $this->orderFactory->create();
        $orderId = is_string($merchantReference) ? $this->salesReferenceLocator->findOrderId($merchantReference) : null;
        if ($orderId) {
            $order->load($orderId);
        }

        $transactionId = $this->getRequest()->getParam('transaction_id');
        if ($transactionId !== null
            && (!is_string($transactionId) || !preg_match('/^[A-Za-z0-9._-]+$/', $transactionId))
        ) {
            $this->messageManager->addErrorMessage(__('Payment failed'));
            return $this->redirectInStore($result, 'checkout/cart');
        }

        $isPaymentFailed = false;

        // processing standard checkout
        if ($transactionId && $order->getId()) {
            try {
                // process() rejects transactions that are unknown to Dintero or were made for another order
                $paymentMethod = $this->paymentMethodFactory->create();
                $paymentMethod->processOrderTransaction($order, $transactionId);
                $isPaymentFailed = $paymentMethod->isTransactionFailed();
            } catch (\Dintero\Checkout\Exception\PaymentInProgressException $e) {
                return $this->redirectPaymentInProgress($result, $transactionId, $e);
            } catch (\Exception $e) {
                $this->logger->error(sprintf(
                    'Could not process transaction %s for order #%s. Error: %s',
                    $transactionId,
                    $order->getIncrementId(),
                    $e->getMessage()
                ));
                $this->messageManager->addErrorMessage(__('Payment failed'));
                return $this->redirectInStore($result, 'checkout/cart');
            }
        }

        // processing express and embedded checkout
        if ($transactionId && !$order->getId()) {

            try {
                $order = $this->createOrder->createFromTransaction($this->checkoutSession->getQuote(), $transactionId);
            } catch (\Dintero\Checkout\Exception\PaymentInProgressException $e) {
                return $this->redirectPaymentInProgress($result, $transactionId, $e);
            } catch (\Dintero\Checkout\Exception\PaymentReleasedException $e) {
                $this->logger->error(sprintf(
                    'No order created for transaction %s. Reason: %s',
                    $transactionId,
                    $e->getMessage()
                ));
                $this->messageManager->addErrorMessage(__(
                    'We received your payment but could not complete your order because your cart has changed. '
                    . 'The payment has been released or will be refunded, and our team will contact you if needed.'
                ));
                return $this->redirectInStore($result, 'checkout/cart');
            } catch (\Dintero\Checkout\Exception\PaymentException $e) {
                $this->logger->error(sprintf(
                    'Could not create order from transaction %s. Error: %s',
                    $transactionId,
                    $e->getMessage()
                ));
                $this->messageManager->addErrorMessage(__('Payment failed'));
                return $this->redirectInStore($result, 'checkout/cart');
            } catch (\Exception $e) {
                $this->logger->critical(sprintf(
                    'Could not create order from transaction %s. Error: %s',
                    $transactionId,
                    $e->getMessage()
                ));
                $this->messageManager->addErrorMessage(__('Something went wrong. Could not place order.'));
                return $this->redirectInStore($result, 'checkout/cart');
            }
        }

        // a payment that was refused has cancelled the order without an exception
        if ($order->getId() && $transactionId && $order->isCanceled()) {
            return $this->redirectCancelledOrder($result, $order, $transactionId, $isPaymentFailed);
        }

        if ($order->getId() && $transactionId) {
            $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId())
                ->setLastQuoteId($order->getQuoteId())
                ->setLastOrderId($order->getId())
                ->setLastRealOrderId($order->getIncrementId())
                ->setLastOrderStatus($order->getStatus());
            return $this->redirectInStore($result, 'checkout/onepage/success');
        }

        /** @var \Magento\Sales\Model\Order\Payment $payment */
        $payment = $order->getPayment();
        if ($order->getId()
            && $this->isOwnPendingDinteroOrder($order)
            && $order->canCancel()
            && !$payment->getAuthorizationTransaction()
        ) {

            if ($sessionId = $order->getPayment()->getAdditionalInformation('session_id')) {
                $this->client->cancelSession($sessionId, $order->getStoreId());
            }

            $order->getPayment()
                ->setTransactionId(null)
                ->cancel();

            $this->restoreCart($order);

            $order->registerCancellation('Payment Failed')->save();
            $this->_eventManager->dispatch('order_cancel_after', ['order' => $order ]);
        }
        $this->messageManager->addErrorMessage(__('Payment failed'));
        return $this->redirectInStore($result, 'checkout/cart');
    }

    /**
     * Redirect to a page of the current store
     *
     * The return URL can name a store the visitor has no store cookie for, e.g. when a payment link was opened in a
     * new browser. Without the store in the URL the next page would be shown in the default store.
     *
     * @param \Magento\Framework\Controller\Result\Redirect $result
     * @param string $path
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirectInStore($result, string $path)
    {
        return $result->setPath($path, ['_scope_to_url' => true]);
    }

    /**
     * Send the shopper of a cancelled order back to the cart
     *
     * The cart is only given back when the payment definitely failed. Otherwise (e.g. the amount did not match) the
     * money may still be authorized, and the shopper must not be invited to pay a second time.
     *
     * @param \Magento\Framework\Controller\Result\Redirect $result
     * @param \Magento\Sales\Model\Order $order
     * @param string $transactionId
     * @param bool $isPaymentFailed
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirectCancelledOrder($result, $order, string $transactionId, bool $isPaymentFailed)
    {
        $this->logger->error(sprintf(
            'Order #%s of transaction %s is cancelled, payment failed: %s',
            $order->getIncrementId(),
            $transactionId,
            $isPaymentFailed ? 'yes' : 'unknown'
        ));

        if (!$isPaymentFailed) {
            $this->messageManager->addErrorMessage(__(
                'Your order was cancelled. Please contact us before you pay again.'
            ));
            return $this->redirectInStore($result, 'checkout/cart');
        }

        // the link may be opened again later: never replace a cart the visitor has started since
        if ($this->isOwnDinteroOrder($order) && !$this->checkoutSession->getQuote()->hasItems()) {
            $this->restoreCart($order);
        }

        $this->messageManager->addErrorMessage(__('Payment failed'));
        return $this->redirectInStore($result, 'checkout/cart');
    }

    /**
     * Give the cart of the order back to the visitor; callers have to check that it is the visitor's own order
     *
     * @param \Magento\Sales\Model\Order $order
     * @return void
     */
    private function restoreCart($order): void
    {
        $quote = $this->quoteFactory->create()->loadByIdWithoutStore($order->getQuoteId());
        $quote->setIsActive(true)->setReservedOrderId(null)->save();
        $this->checkoutSession->replaceQuote($quote);
    }

    /**
     * Tell the shopper that the outcome is still open: the callback decides about the payment
     *
     * @param \Magento\Framework\Controller\Result\Redirect $result
     * @param string $transactionId
     * @param \Exception $e
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirectPaymentInProgress($result, string $transactionId, \Exception $e)
    {
        $this->logger->warning(sprintf(
            'Transaction %s is left to the Dintero callback: %s',
            $transactionId,
            $e->getMessage()
        ));
        $this->messageManager->addNoticeMessage(__(
            'Your payment is still being processed. Please do not pay again: '
            . 'you will receive an email once your order is confirmed. If you do not receive it, please contact us.'
        ));
        return $this->redirectInStore($result, 'checkout/cart');
    }

    /**
     * Check that the order is this visitor's own Dintero order that still awaits payment.
     *
     * Without a provider transaction id the request is unauthenticated, so only act on the order
     * this visitor's checkout session has just placed, paid with Dintero and still awaiting payment.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    private function isOwnPendingDinteroOrder(\Magento\Sales\Model\Order $order): bool
    {
        return $this->isOwnDinteroOrder($order)
            && in_array(
                $order->getState(),
                [\Magento\Sales\Model\Order::STATE_NEW, \Magento\Sales\Model\Order::STATE_PENDING_PAYMENT],
                true
            );
    }

    /**
     * Check that the order is the one this visitor's checkout session has placed last, paid with Dintero
     *
     * The increment id alone is not enough: an order of another visitor can have the same one in another store.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    private function isOwnDinteroOrder(\Magento\Sales\Model\Order $order): bool
    {
        $lastRealOrderId = (string)$this->checkoutSession->getLastRealOrderId();
        $payment = $order->getPayment();

        return $order->getId()
            && (int)$this->checkoutSession->getLastOrderId() === (int)$order->getId()
            && $lastRealOrderId !== ''
            && hash_equals($lastRealOrderId, (string)$order->getIncrementId())
            && $payment
            && $payment->getMethod() === \Dintero\Checkout\Model\Dintero::METHOD_CODE;
    }
}
