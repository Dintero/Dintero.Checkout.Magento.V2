<?php

namespace Dintero\Checkout\Model;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Model\ResourceModel\Quote;
use Psr\Log\LoggerInterface;
use Magento\Sales\Model\OrderFactory;

/**
 * Class ExpressCallback
 *
 * @package Dintero\Checkout\Model
 */
class ExpressCallback implements \Dintero\Checkout\Api\ExpressCallbackInterface
{
    /**
     * @var LoggerInterface $logger
     */
    protected $logger;

    /**
     * @var RequestInterface $request
     */
    protected $request;

    /**
     * @var SerializerInterface $serializer
     */
    protected $serializer;

    /**
     * @var DataObjectFactory $dataObjectFactory
     */
    protected $dataObjectFactory;

    /**
     * @var Quote $quoteResource
     */
    protected $quoteResource;

    /**
     * @var QuoteFactory $quoteFactory
     */
    protected $quoteFactory;

    /**
     * @var ObjectManagerInterface $objectManager
     */
    protected $objectManager;

    /**
     * @var OrderFactory|\Magento\Sales\Model\OrderFactory $orderFactory
     */
    protected $orderFactory;

    /**
     * @var CreateOrder $createOrder
     */
    protected $createOrder;

    /**
     * @var DinteroFactory $paymentMethodFactory
     */
    protected $paymentMethodFactory;

    /**
     * @var SalesReferenceLocator
     */
    private $salesReferenceLocator;

    /**
     * ExpressCallback constructor.
     * @param LoggerInterface $logger
     * @param RequestInterface $request
     * @param SerializerInterface $serializer
     * @param DataObjectFactory $dataObjectFactory
     * @param Quote $quoteResource
     * @param QuoteFactory $quoteFactory
     * @param ObjectManagerInterface $objectManager
     * @param OrderFactory $orderFactory
     * @param CreateOrder $createOrder
     * @param DinteroFactory $paymentMethodFactory
     * @param SalesReferenceLocator|null $salesReferenceLocator
     */
    public function __construct(
        LoggerInterface $logger,
        RequestInterface $request,
        SerializerInterface $serializer,
        DataObjectFactory $dataObjectFactory,
        Quote $quoteResource,
        QuoteFactory $quoteFactory,
        ObjectManagerInterface $objectManager,
        OrderFactory $orderFactory,
        CreateOrder $createOrder,
        DinteroFactory $paymentMethodFactory,
        ?SalesReferenceLocator $salesReferenceLocator = null
    ) {
        $this->logger = $logger;
        $this->request = $request;
        $this->serializer = $serializer;
        $this->dataObjectFactory = $dataObjectFactory;
        $this->quoteResource = $quoteResource;
        $this->quoteFactory = $quoteFactory;
        $this->objectManager = $objectManager;
        $this->orderFactory = $orderFactory;
        $this->createOrder = $createOrder;
        $this->paymentMethodFactory = $paymentMethodFactory;
        $this->salesReferenceLocator = $salesReferenceLocator
            ?? ObjectManager::getInstance()->get(SalesReferenceLocator::class);
    }

    /**
     * @return mixed|void
     * @throws WebapiException
     */
    public function execute()
    {
        $request = $this->dataObjectFactory->create([
            'data' => $this->serializer->unserialize($this->request->getContent())
        ]);

        try {

            if (!$request->getMerchantReference()) {
                $request->setMerchantReference($this->request->getParam('merchant_reference'));
            }

            // the callback URL carries the store code, and an increment id is unique per store only
            /** @var \Magento\Sales\Model\Order $order */
            $order = $this->orderFactory->create();
            $orderId = $this->salesReferenceLocator->getOrderId((string)$request->getMerchantReference());
            if ($orderId) {
                $order->load($orderId);
                $this->paymentMethodFactory->create()->processOrderTransaction($order, $request->getId());
                return;
            }

            $this->createOrder->createFromTransactionReference($request->getId());
            return;
        } catch (\Dintero\Checkout\Exception\PaymentCancelException $e) {
            // CreateOrder already cleared the cart's Dintero session so that a new one is initialized
            $this->logger->info(sprintf(
                'Payment failed for order %s. Reason: %s',
                $request->getMerchantReference(),
                $e->getMessage()
            ));
        } catch (\Dintero\Checkout\Exception\PaymentException $e) {
            $this->logger->info(sprintf(
                'Payment failed. Order id: %s. Reason: %s. Request Body: %s',
                $request->getMerchantReference(),
                $e->getMessage(),
                $this->request->getContent()
            ));
        } catch (\Exception $e) {
            $this->logger->critical(sprintf(
                'Could not create order on callback. Order id: %s. Error: %s. Request Body: %s',
                $request->getMerchantReference(),
                $e->getMessage(),
                $this->request->getContent()
            ));
            // Dintero retries on 5xx only; the REST API would answer a LocalizedException with a final 4xx
            throw new WebapiException(
                __('The callback could not be processed, please retry.'),
                0,
                WebapiException::HTTP_INTERNAL_ERROR
            );
        }
    }
}
