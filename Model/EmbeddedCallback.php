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
 * Class EmbeddedCallback
 *
 * @package Dintero\Checkout\Model
 */
class EmbeddedCallback implements \Dintero\Checkout\Api\EmbeddedCallbackInterface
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
     * @var QuoteFactory $quoteFactory
     */
    protected $quoteFactory;

    /**
     * @var Quote $quoteResource
     */
    protected $quoteResource;

    /**
     * @var ObjectManagerInterface $objectManager
     */
    protected $objectManager;

    /** @var \Magento\Sales\Model\OrderFactory */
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
     * EmbeddedCallback constructor.
     *
     * @param LoggerInterface $logger
     * @param RequestInterface $request
     * @param SerializerInterface $serializer
     * @param QuoteFactory $quoteFactory
     * @param Quote $quoteResource
     * @param DataObjectFactory $dataObjectFactory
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
        QuoteFactory $quoteFactory,
        Quote $quoteResource,
        DataObjectFactory $dataObjectFactory,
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
        $this->quoteResource =  $quoteResource;
        $this->quoteFactory =  $quoteFactory;
        $this->objectManager = $objectManager;
        $this->orderFactory = $orderFactory;
        $this->createOrder = $createOrder;
        $this->paymentMethodFactory = $paymentMethodFactory;
        $this->salesReferenceLocator = $salesReferenceLocator
            ?? ObjectManager::getInstance()->get(SalesReferenceLocator::class);
    }

    /**
     * @return mixed|void
     */
    public function execute()
    {
        try {

            $request = $this->dataObjectFactory->create([
                'data' => $this->serializer->unserialize($this->request->getContent())
            ]);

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
        } catch (\Dintero\Checkout\Exception\PaymentCancelException $e) {
            // CreateOrder already cleared the cart's Dintero session so that a new one is initialized
            $this->logger->info(sprintf(
                'Payment cancelled for order %s. Reason: %s',
                $request->getMerchantReference(),
                $e->getMessage()
            ));
        } catch (\Dintero\Checkout\Exception\PaymentException $e) {
            $this->logger->info(sprintf(
                'Payment declined for order %s. Reason: %s',
                $request->getMerchantReference(),
                $e->getMessage()
            ));
        } catch (\Exception $e) {
            $this->logger->critical($e);
            // Dintero retries on 5xx only; the REST API would answer a LocalizedException with a final 4xx
            throw new WebapiException(
                __('The callback could not be processed, please retry.'),
                0,
                WebapiException::HTTP_INTERNAL_ERROR
            );
        }
    }
}
