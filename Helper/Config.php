<?php

namespace Dintero\Checkout\Helper;

use Dintero\Checkout\Model\Api\Client;
use Dintero\Checkout\Model\Dintero;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Config extends AbstractHelper
{
    /*
     * XPATH Check if the payment method is active
     */
    public const XPATH_IS_ACTIVE = 'payment/dintero/active';

    /*
     * XPATH for client id
     */
    public const XPATH_CLIENT_ID = 'payment/dintero/client_id';

    /*
     * XPATH for client secret
     */
    public const XPATH_CLIENT_SECRET = 'payment/dintero/client_secret';

    /*
     * On Hold Order Status
     */
    public const XPATH_ON_HOLD_STATUS = 'payment/dintero/order_on_hold_status';

    /*
     * XPATH for account id
     */
    public const XPATH_ACCOUNT_ID = 'payment/dintero/account_id';

    /*
     * XPATH for environment
     */
    public const XPATH_ENVIRONMENT = 'payment/dintero/environment';

    /*
     * XPATH for profile id
     */
    public const XPATH_PROFILE_ID = 'payment/dintero/checkout_profile_id';

    /*
     * Payment action
     */
    public const XPATH_PAYMENT_ACTION = 'payment/dintero/payment_action';

    /*
     * Logo Type
     */
    public const XPATH_LOGO_TYPE = 'payment/dintero/logo_type';

    /*
     * Logo Color
     */
    public const XPATH_LOGO_COLOR = 'payment/dintero/logo_color';

    /*
     * Logo width in pixels
     */
    public const XPATH_LOGO_WIDTH = 'payment/dintero/logo_width';

    /*
     * Checkout Language
     */
    public const XPATH_LANGUAGE = 'payment/dintero/language';

    /*
     * XPATH Embedded checkout enabled
     */
    public const XPATH_IS_EMBEDDED = 'payment/dintero/is_embedded';

    /*
     * Embed Type
     */
    public const XPATH_EMBED_TYPE = 'payment/dintero/embed_type';

    /*
     * Embed Type
     */
    public const XPATH_IS_POPOUT = 'payment/dintero/is_popout';

    /*
     * XPATH Express checkout enabled
     */
    public const XPATH_IS_EXPRESS = 'payment/dintero/is_express';

    /*
     * XPATH Express button image
     */
    public const XPATH_EXPRESS_BUTTON_IMAGE = 'payment/dintero/express_button_type';

    /*
     * Create Invoice
     */
    public const XPATH_CREATE_INVOICE = 'payment/dintero/create_invoice';

    /*
     * Shipping methods map
     */
    public const XPATH_PICKUP_METHODS = 'payment/dintero/shipping_methods_map';

    /*
     * Shipping methods map
     */
    public const XPATH_UNSPECIFIED_METHODS = 'payment/dintero/unspecified_methods_map';

    /*
     * Allow ship-to-different address
     */
    public const XPATH_ALLOW_DIFF_SHIP_ADDR = 'payment/dintero/allow_different_shipping';

    /*
     * Allowed customer types
     */
    public const XPATH_ALLOW_CUSTOMER_TYPES = 'payment/dintero/allowed_customer_types';

    /*
     * Default callback delay in seconds
     */
    public const DEFAULT_CALLBACK_DELAY = 30;

    /*
     * Default logo width
     */
    public const DEFAULT_LOGO_WIDTH = 500;

    /*
     * Default logo color
     */
    public const DEFAULT_LOGO_COLOR = '#c4c4c4';

    /*
     * Enable pay button on product page
     */
    public const XPATH_PRODUCT_PAGE_BUTTON_ENABLED = 'payment/dintero/product_page_button_enabled';

    /*
     * Enable pay button on minicart and cart
     */
    public const XPATH_CART_BUTTON_ENABLED = 'payment/dintero/cart_button_enabled';

    /*
     * Number of days for session expiration
     */
    public const XPATH_SESSION_EXP_DAY = 'payment/dintero/expiration_days';

    /*
     * Payment Email Template
     */
    public const XPATH_PAYMENT_EMAIL_TPL = 'payment/dintero/payment_email';

    /*
     * Line Id Field
     */
    public const XPATH_ID_FIELD = 'payment/dintero/id_field';

    /**
     * Encryptor object used to encrypt/decrypt sensitive data
     *
     * @var EncryptorInterface $encryptor
     */
    private $encryptor;

    /** @var StoreManagerInterface $storeManager */
    private $storeManager;

    /**
     * Define class dependencies
     *
     * @param Context $context
     * @param EncryptorInterface $encryptor
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        Context               $context,
        EncryptorInterface    $encryptor,
        StoreManagerInterface $storeManager
    ) {
        parent::__construct($context);
        $this->encryptor = $encryptor;
        $this->storeManager = $storeManager;
    }

    /**
     * Checking whether the payment method is active or not
     *
     * @param Store|null $store
     * @return bool
     */
    public function isActive(?Store $store = null)
    {
        $store = $store ?? $this->storeManager->getStore();
        return $this->scopeConfig->isSetFlag(self::XPATH_IS_ACTIVE, $store->getScopeType());
    }

    /**
     * Retrieving payment session url
     *
     * @return string
     */
    public function getPlaceOrderUrl()
    {
        return $this->_getUrl('dintero/payment/place');
    }

    /**
     * Retrieving client id from configuration
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getClientId($scopeCode = null)
    {
        return $this->encryptor->decrypt(
            $this->scopeConfig->getValue(self::XPATH_CLIENT_ID, ScopeInterface::SCOPE_STORE, $scopeCode)
        );
    }

    /**
     * Retrieving client secret from configuration
     *
     * @param int|string|null $scopeCode
     * @return string
     */
    public function getClientSecret($scopeCode = null)
    {
        return $this->encryptor->decrypt(
            $this->scopeConfig->getValue(self::XPATH_CLIENT_SECRET, ScopeInterface::SCOPE_STORE, $scopeCode)
        );
    }

    /**
     * Retrieving account id from configuration
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getAccountId($scopeCode = null)
    {
        return $this->scopeConfig->getValue(self::XPATH_ACCOUNT_ID, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieving environment
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getEnvironment($scopeCode = null)
    {
        return $this->scopeConfig->isSetFlag(
            self::XPATH_ENVIRONMENT,
            ScopeInterface::SCOPE_STORE,
            $scopeCode
        ) ? 'T' : 'P';
    }

    /**
     * Retrieving account id with environment prefix
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getFullAccountId($scopeCode = null)
    {
        return $this->getEnvironment($scopeCode) . $this->getAccountId($scopeCode);
    }

    /**
     * Retrieving callback url
     *
     * The server-to-server callback has to be handled in the store of the order: increment ids are unique per store
     * only.
     *
     * @param string|null $storeCode store of the order; null means the current store
     * @return string
     */
    public function getCallbackUrl($storeCode = null)
    {
        return $this->getStoreUrl('dintero/payment/response', $storeCode, [
            'method' => 'POST',
            'delay_callback' => self::DEFAULT_CALLBACK_DELAY,
            'report_error' => 'true',
            'includes' => 'session',
        ]);
    }

    /**
     * URL that is handled in the given store, whichever store is the current one
     *
     * The store is named by ___store when its code is not part of URLs. "_scope_to_url" cannot be used for that: it
     * adds the current store, which is "admin" for an order created in the admin.
     *
     * @param string $route
     * @param string|null $storeCode null means the current store
     * @param array $query
     * @return string
     */
    private function getStoreUrl(string $route, $storeCode = null, array $query = [])
    {
        $storeCode = $this->storeManager->getStore($storeCode)->getCode();

        if (!$this->storeManager->hasSingleStore()
            && !$this->scopeConfig->isSetFlag(Store::XML_PATH_STORE_IN_URL, ScopeInterface::SCOPE_STORE, $storeCode)
        ) {
            $query[StoreManagerInterface::PARAM_NAME] = $storeCode;
        }

        return $this->_getUrl($route, ['_scope' => $storeCode, '_query' => $query]);
    }

    /**
     * Retrieving profile id from configuration
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getProfileId($scopeCode = null)
    {
        return $this->encryptor->decrypt(
            $this->scopeConfig->getValue(self::XPATH_PROFILE_ID, ScopeInterface::SCOPE_STORE, $scopeCode)
        );
    }

    /**
     * Retrieving return url
     *
     * @param string|null $storeCode store of the order; null means the current store
     * @return string
     */
    public function getReturnUrl($storeCode = null)
    {
        return $this->getStoreUrl('dintero/payment/success', $storeCode);
    }

    /**
     * Retrieving invoice pay success url
     *
     * @return string
     */
    public function getInvoicePayUrl()
    {
        return $this->_getUrl('sales/order/history');
    }

    /**
     * Retrieving Shipping url callback
     *
     * @param string $storeCode
     * @return string
     */
    public function getShippingCallbackUrl($storeCode)
    {
        return $this->_getUrl(sprintf('rest/%s/V1', $storeCode), ['dintero' => 'shipping']);
    }

    /**
     * Retrieve coupon callback URL
     *
     * @param string|int $storeCode
     * @return string
     */
    public function getCouponCallbackUrl($storeCode)
    {
        return $this->_getUrl(sprintf('rest/%s/V1', $storeCode), ['dintero' => 'coupon']);
    }

    /**
     * Retrieve express checkout callback
     *
     * @param string|int $storeCode
     * @return string
     */
    public function getExpressCheckoutCallback($storeCode)
    {
        return $this->_getUrl(
            sprintf('rest/%s/V1', $storeCode),
            [
                'dintero' => 'express',
                '_query' => [
                    'method' => 'POST',
                    'delay_callback' => self::DEFAULT_CALLBACK_DELAY,
                    'report_error' => 'true',
                    'includes' => 'session',
                ]
            ]
        );
    }

    /**
     * Retrieve embedded checkout callback url
     *
     * @param string|int $storeCode
     * @return string
     */
    public function getEmbeddedCheckoutCallback($storeCode)
    {
        return $this->_getUrl(
            sprintf('rest/%s/V1', $storeCode),
            [
                'dintero' => 'embedded',
                '_query' => [
                    'method' => 'POST',
                    'delay_callback' => self::DEFAULT_CALLBACK_DELAY,
                    'report_error' => 'true',
                    'includes' => 'session',
                ]
            ]
        );
    }

    /**
     * Invoice call back url
     *
     * @param Invoice $invoice
     * @return string
     */
    public function getInvoiceCallBackUrl(Invoice $invoice)
    {
        return $this->_getUrl('dintero/invoice/response', ['invoice_id' => $invoice->getId()]);
    }

    /**
     * Retrieving logo type
     *
     * @return string
     */
    public function getLogoType()
    {
        return $this->scopeConfig->isSetFlag(self::XPATH_LOGO_TYPE) ? 'mono' : 'colors';
    }

    /**
     * Retrieving logo color
     *
     * @return string
     */
    public function getLogoColor()
    {
        $value = $this->scopeConfig->getValue(self::XPATH_LOGO_COLOR);
        return $value ?: self::DEFAULT_LOGO_COLOR;
    }

    /**
     * Retrieving logo width
     *
     * @return int
     */
    public function getLogoWidth()
    {
        $value = $this->scopeConfig->getValue(self::XPATH_LOGO_WIDTH);
        return $value ?: self::DEFAULT_LOGO_WIDTH;
    }

    /**
     * Retrieving footer logo url
     *
     * @return string
     */
    public function getFooterLogoUrl()
    {
        return $this->getProfileId() ? $this->getCheckoutLogoUrl() : $this->getDefaultLogoUrl();
    }

    /**
     * Retrieving default logo url
     *
     * @return string
     */
    public function getDefaultLogoUrl()
    {
        $baseUrl = Client::CHECKOUT_API_BASE_URL;
        $pattern = '%s/branding/logos/visa_mastercard_vipps_swish_walley/'
            . 'variant/%s/colors/color/%s/width/%d/dintero_left_frame.svg';

        if ($this->scopeConfig->isSetFlag(self::XPATH_LOGO_TYPE)) {
            $pattern = '%s/branding/logos/visa_mastercard_vipps_swish_walley/'
                . 'variant/%s/color/%s/width/%d/dintero_left_frame.svg';
        }

        return sprintf(
            $pattern,
            $baseUrl,
            $this->getLogoType(),
            str_replace('#', '', $this->getLogoColor()),
            $this->getLogoWidth()
        );
    }

    /**
     * Retrieving checkout logo url
     *
     * @param int|string|null $scopeCode
     * @return string
     */
    public function getCheckoutLogoUrl($scopeCode = null)
    {
        $baseUrl = Client::CHECKOUT_API_BASE_URL;
        $pattern = '%s/branding/accounts/%s/profiles/%s/'
            . 'variant/%s/color/%s/width/%d/dintero_left_frame.svg';

        return sprintf(
            $pattern,
            $baseUrl,
            $this->getFullAccountId($scopeCode),
            $this->getProfileId($scopeCode),
            $this->getLogoType(),
            str_replace('#', '', $this->getLogoColor()),
            $this->getLogoWidth()
        );
    }

    /**
     * Retrieving language code
     *
     * @param int|string|null $scope
     * @return string
     */
    public function getLanguage($scope = null)
    {
        return str_replace('_', '-', $this->scopeConfig->getValue(
            self::XPATH_LANGUAGE,
            ScopeInterface::SCOPE_STORE,
            $scope
        ));
    }

    /**
     * Resolving checkout URL
     *
     * @param string $url
     * @return string
     */
    public function resolveCheckoutUrl($url)
    {
        // phpcs:disable
        $queryParams = parse_url($url, PHP_URL_QUERY);
        // phpcs:enable
        $queryParams['language'] = $this->getLanguage();
        list($baseUrl) = explode('?', $url);
        return implode('?', [$baseUrl, http_build_query($queryParams)]);
    }

    /**
     * Checking whether embedded checkout is enabled
     *
     * @return bool
     */
    public function isEmbedded()
    {
        return $this->scopeConfig->isSetFlag(self::XPATH_IS_EMBEDDED, ScopeInterface::SCOPE_WEBSITE);
    }

    /**
     * Checking if express checkout is enabled
     *
     * @return bool
     */
    public function isExpress()
    {
        return $this->scopeConfig->isSetFlag(self::XPATH_IS_EXPRESS, ScopeInterface::SCOPE_WEBSITE);
    }

    /**
     * Checking if payment button is enabled for product page
     *
     * @return bool
     */
    public function isProductPagePaymentButtonEnabled()
    {
        return $this->isActive()
            && $this->isExpress()
            && $this->scopeConfig->isSetFlag(self::XPATH_PRODUCT_PAGE_BUTTON_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Check if cart and minicart buttons should be enabled
     *
     * @return bool
     */
    public function showExpressCartButton()
    {
        return $this->isActive()
            && $this->isExpress()
            && $this->scopeConfig->isSetFlag(self::XPATH_CART_BUTTON_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Retrieving payment action
     *
     * @param int|string $scopeCode
     * @return string
     */
    public function getPaymentAction($scopeCode = null)
    {
        return $this->scopeConfig->getValue(self::XPATH_PAYMENT_ACTION, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Check if auto-capture is enabled
     *
     * @param int|string $scopeCode
     * @return bool
     */
    public function isAutocaptureEnabled($scopeCode = null)
    {
        return $this->getPaymentAction($scopeCode) == Dintero::ACTION_AUTHORIZE_CAPTURE;
    }

    /**
     * Retrieve express button image
     *
     * @param int|string|null $scopeCode
     * @return string
     */
    public function getExpressButtonImage($scopeCode = null)
    {
        return $this->scopeConfig->getValue(self::XPATH_EXPRESS_BUTTON_IMAGE, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve on-hold status
     *
     * @param string|null $scopeCode
     * @return mixed
     */
    public function getOnHoldOrderStatus($scopeCode = null)
    {
        return $this->scopeConfig->getValue(self::XPATH_ON_HOLD_STATUS, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve payment link email template
     *
     * @param string $scopeCode
     * @return mixed
     */
    public function getPaymentLinkTemplate($scopeCode = null)
    {
        return $this->scopeConfig->getValue(self::XPATH_PAYMENT_EMAIL_TPL, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve sender name
     *
     * @param string $scopeCode
     * @return string
     */
    public function getSenderName($scopeCode = null)
    {
        return $this->scopeConfig->getValue('trans_email/ident_support/name', ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve sender email
     *
     * @param string $scopeCode
     * @return string
     */
    public function getSenderEmail($scopeCode = null)
    {
        return $this->scopeConfig->getValue('trans_email/ident_support/email', ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve session expiration in days
     *
     * @return mixed
     */
    public function getSessionExpirationDays()
    {
        return $this->scopeConfig->getValue(self::XPATH_SESSION_EXP_DAY);
    }

    /**
     * Retrieve session expiration date time
     *
     * @return integer
     */
    public function getSessionExpirationDate()
    {
        return strtotime(sprintf('+%dday', $this->getSessionExpirationDays()));
    }

    /**
     * Check if invoice has to be created for authorize_only action mode
     *
     * @param string|null $scopeCode
     * @return bool
     */
    public function canCreateInvoice($scopeCode = null)
    {
        return $this->scopeConfig->isSetFlag(self::XPATH_CREATE_INVOICE, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Retrieve pickup methods list
     *
     * @param string $scopeCode
     * @return array
     */
    public function getPickupMethods($scopeCode = null)
    {
        return explode(
            ',',
            $this->scopeConfig->getValue(self::XPATH_PICKUP_METHODS, ScopeInterface::SCOPE_STORE, $scopeCode) ?? ''
        );
    }

    /**
     * Retrieve pickup methods list
     *
     * @param string $scopeCode
     * @return array
     */
    public function getUnspecifiedMethods($scopeCode = null)
    {
        return explode(
            ',',
            $this->scopeConfig->getValue(self::XPATH_UNSPECIFIED_METHODS, ScopeInterface::SCOPE_STORE, $scopeCode) ?? ''
        );
    }

    /**
     * Retrieve line id generation logic key
     *
     * @return string
     */
    public function getLineIdFieldName()
    {
        return $this->scopeConfig->getValue(self::XPATH_ID_FIELD);
    }

    /**
     * Retrieve embed type
     *
     * @param string $scopeCode
     * @return string
     */
    public function getEmbedType($scopeCode = null)
    {
        $embedType = $this->scopeConfig->getValue(self::XPATH_EMBED_TYPE, ScopeInterface::SCOPE_STORE, $scopeCode);
        return $embedType === Client::TYPE_EXPRESS ? Client::TYPE_EXPRESS : Client::TYPE_EMBEDDED;
    }

    /**
     * Check if embedded express is enabled
     *
     * @param string $scopeCode
     * @return bool
     */
    public function isEmbeddedExpress($scopeCode = null)
    {
        return $this->getEmbedType($scopeCode) === Client::TYPE_EXPRESS;
    }

    /**
     * Check if embedded checkout popout mode is enabled
     *
     * @param string|int $scopeCode
     * @return bool
     */
    public function isPopOut($scopeCode = null)
    {
        return $this->scopeConfig->isSetFlag(self::XPATH_IS_POPOUT, ScopeInterface::SCOPE_STORE, $scopeCode);
    }

    /**
     * Allow ship-to-different address
     *
     * @param string|null $scopeCode
     * @return string[]
     */
    public function getDifferentShippingAddressCustomerTypes($scopeCode = null)
    {
        $value = $this->scopeConfig->getValue(
            self::XPATH_ALLOW_DIFF_SHIP_ADDR,
            ScopeInterface::SCOPE_STORE,
            $scopeCode
        );
        return $value ? explode(',', $value) : [];
    }

    /**
     * Retrieve allowed customer types
     *
     * @param string|int $scopeCode
     * @return string[]
     */
    public function getAllowedCustomerTypes($scopeCode = null)
    {
        $value = $this->scopeConfig->getValue(
            self::XPATH_ALLOW_CUSTOMER_TYPES,
            ScopeInterface::SCOPE_STORE,
            $scopeCode
        );
        return $value ? explode(',', $value) : [];
    }
}
