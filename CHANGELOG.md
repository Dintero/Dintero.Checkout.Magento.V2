# Changelog

1.8.33
- callbacks now resolve the quote from the transaction's merchant_reference as returned by the Dintero API instead of trusting request data;
- a transaction is only turned into an order while the cart is still on the Dintero session it was paid in (both ids taken server side); a payment from a superseded session is released instead; the request-supplied session id check in the embedded/express callbacks was removed;
- a cancelled payment clears the cart's Dintero session on every path (success return and callbacks), so a new session is initialized;
- quotes and orders are looked up by merchant reference within one store (Magento only guarantees increment ids to be unique per store): callbacks use the store of the callback URL, the success page the shopper's store; the redirect-flow callback URL now names the order's store (`___store` when store codes are not in URLs);
- the return URL names the store of the order as well, and both URLs name it correctly for orders created in the admin: paying through a payment link ends on the success page of the right store and the callback finds the order;
- links sent before this version, which do not name the store, still find an order of another store when no other order has the same number;
- an order that only has its payment link stored accepts a payment of exactly that link;
- the standard checkout uses the "create invoice" setting of the order's store, and reading a transaction before a capture and cancelling a session use the Dintero account of that store;
- added `Dintero\Checkout\Model\Dintero::processOrderTransaction()` for callers that already have the order; `process()` keeps working and looks the order up in the current store first;
- prevented duplicate orders when the success return and the callback arrive at the same time; a Dintero transaction can back only one order;
- a payment that belongs to a cart or order of another store is never released: a callback sent to the wrong store can no longer void a valid authorization;
- express and embedded callbacks answer unexpected errors with HTTP 500 instead of 4xx, so that Dintero retries them, and the admin is notified once when a paid transaction could not be turned into an order;
- success page: when the shopper returns without the cart the payment was made for, the payment is left to the callback and the shopper is told not to pay again;
- a Dintero transaction is also recognized by the ids Magento derives from it (`<id>-capture`, `<id>-void`, `<id>-refund`) when checking whether it already backs an order;
- fixed the online paid amount being counted twice, with a second history comment, when the callback followed for an order that was created from an already captured payment;
- prevented duplicate invoices and a false "Payment failed" when the success return and the callback process the payment of the same existing order at the same time: both are serialized with the lock used for order creation and work on a freshly loaded order;
- validated that the transaction amount covers the quote; when the cart changed after payment, no order is created, the authorization is voided and a captured amount is reported to the admin for refund;
- orders created from an inactive (merged) cart are put on hold for admin review;
- verified that a transaction belongs to the order before processing it;
- an order that already has a payment transaction is only updated by that same Dintero transaction; another transaction with the same merchant reference (e.g. a retried session) can no longer capture or decline it;
- an order without a payment transaction only accepts a payment made in a Dintero session stored on that order (standard, express or embedded); a callback for another store's order with the same number can no longer pay or cancel it;
- the session of a payment is taken from the Dintero API instead of the callback URL, so a wrong `session_id` in the URL can no longer cancel an order;
- orders created in the admin also store the Dintero session of their payment link; the link is only saved and sent when Dintero returned both;
- success page: validated the transaction id format and show an error instead of failing when the transaction cannot be processed;
- success page: only the shopper's own pending Dintero order is cancelled; an order of another store with the same number is not mistaken for it;
- success page: the shopper stays in the store named by the return URL when redirected to the success page or the cart;
- success page: an order that was cancelled because its payment was refused no longer ends on the success page; the shopper gets the cart back when the payment failed, and is asked to contact the shop when the money may still be authorized;
- a CANCELLED transaction declines the order on the standard checkout return/callback instead of placing it;
- AUTHORIZATION_VOIDED is now treated as a failed transaction status, both when creating an order from a transaction and on the standard checkout return/callback, so a voided authorization declines the order instead of placing it;
- every id interpolated into a Dintero URL path (transaction, session and account ids) is now URL-encoded, including capture, refund, void, session update/cancel, auth token requests and the admin backoffice transaction link;
- updated the plugin version reported to Dintero (Dintero-System-Plugin-Version header);

1.8.32
- fixed online capture/refund item grouping: items are now keyed by order item id; previously unsaved invoice items (null id) collapsed all products into a single line and caused a "null as array offset" error on PHP 8.5, and bundle children were grouped by the invoice/creditmemo id;

1.8.31
- added transaction amount and currency validation before an order is invoiced;
- fixed error when preparing session data for a sales object without shipping or billing address;
- express checkout: persist the Dintero session id on the quote payment when initiating the session;
- shipping and discount-code callbacks now verify the request against the quote's stored Dintero session id;
- added logging when a shipping/discount-code callback is rejected;

1.8.30
- fixed missing customer first/last name when creating an order from a transaction;

1.8.29
- Magento 2.4.1 and PHP7.4 backward compatibility fixed;

1.8.28
- updated CSP rules;

1.8.27
- added vat_amount to authorization capture flow;
- adjusted order item amount logic calculation;

1.8.26
- added support for MageWorx_GiftCards;

1.8.25
- implemented support of discounts;

1.8.24
- adjusted logic to properly handle completed session during init;

1.8.23
- added item description for invoice capture;

1.8.22
- fixed missing customer email in Dintero backoffice;
- improved Dintero session validation;
- Changed log level for cancelled and declined transactions and sessions;

1.8.21
- added billing address fields to embedded checkout;
- fixed payment link issue per-store;
- fixed issue with incorrect shipping method on express checkout;

1.8.20
- Added PHP8.4 compatibility

1.8.19
- fixed bundle product totals calculation and capture;

1.8.18
- improved handling of cancelled transactions

v1.8.17
- improved failed payment handler logic 
- fixed tax percent on shipping callback
- added company name to address mapping
- stripping tags added for checkout agreement text during Dintero session initialization

v1.8.16
- added customer types option for express checkout in admin config

v1.8.15
- fixed issue with clearing coupon code from quote on embedded express checkout

v1.8.14
- fix shipping options auto-refresh for embedded express checkout
- fixed namespace for \Magento\Framework\DB\TransactionFactory on \Dintero\Checkout\Model\Dintero class

v1.8.13
- added logic to send items data during refund call

v1.8.12
- fixed order invoice totals when a pending invoice is created after authorization

v1.8.11
- fixed issue with Dintero session amount when shipping method changed

v1.8.10
- fix the 'Invalid state change requested' error.

v1.8.9
- admin order view transaction status logic updated
- admin order view transaction link fixed

v1.8.8
- fixed fraud check flag
- fixed language per store option

v1.8.7
- Fixed broken admin order view if no transaction linked to order

v1.8.4
- corrected use of urlencode with PHP 8.1

v1.8.4
- checkout agreements support added.

v1.8.3
- fixed Payment Action in admin config not applied when Authorize and Capture selected.
- Magento 2.4.7 compatibility added
- added Dintero transaction status to admin order view
- added link to Dintero transaction on admin order view 

v1.8.2
- added embedded popout functionality
- added embedded express functionality
- added embedded express with popout functionality
- implemented coupon codes support for express checkout
- logged in customer address pre-fill
- ship-to-different address support added

v1.8.1
- callback error handling implemented

v1.8.0
- added line_id generation logic options

v1.7.15
- Fixed item calculation amount

v1.7.14
- Added option to allow selection of 'unspecified' delivery method

v1.7.13
- Session update logic when coupon code changes re-worked.

v1.7.12
- fixed logic to update Dintero session when coupon code is applied/cancelled.

v1.7.11
- Fixed duplicate embedded checkout iframe

v1.7.10
- Fixed Authorization transaction handling and Fetch info
- Fixed Order creation error
- Fixed authorization transaction handling

v1.7.9
- Added Authorized transaction handling for callbacks
- Fixed Fetch transaction info functionality

v1.7.8
- workaround for shipping callback added.

v1.7.7
- Fixed javascript error during Dintero checkout initialization

v1.7.6
- Fix capture logic
- Fix compatibility with Magento 2.4.6

v1.7.5
- Added option allowing to configure which delivery method is pickup

v1.7.4
- Fixed embedded checkout session initialization when embedded checkout is disabled

v1.7.3
- fixed error if there was no authorization transaction

v1.7.2
- fixed issue happening with authorize & capture transactions after redirect to success page

v1.7.1
- order confirmation email is sent when creating order from transaction
 
v1.7.0
- version updated
- syntax error fixed

v1.6.21
- Fixed issue with wrong shipping tax amount and percent values during express checkout

v1.6.20
- Added observer to set invoice as sales document during capture

v1.6.19
- Dintero Payment Method column added to sales order grid

v1.6.18
- Fixed issue with duplicate sessions

v1.6.17
- Error caused by wrong email id fixed.

v1.6.16
- Throw exception for embedded checkout callback

v1.6.15
- Added option to auto-create invoice for authorized transaction 
- default payment action changed to "authorize"
- store hardcode removed from callback urls

- v1.6.14
- Added option to auto-create invoice for authorized transaction 
- default payment action changed to "authorize"
- store hardcode removed from callback urls

v1.6.13
- Http Client Timeout increased

v1.6.12
- added payment product info to admin
- fixed dependency of Dintero\Checkout\Model\Api\Client::prepareData

v1.6.11
- Dintero On Hold order status added
- new option added admin configuration allowing to select order status for ON_HOLD Dintero transaction

v1.6.10
- Compatibility with Magento 2.3 fixed.

v1.6.9
- [Object] error fixed on checkout

v1.6.8
- Order Processing Log Extended

v1.6.7
- added check for authorization transaction on the return url to avoid cancelling orders on the second request
- vat number and organization name is sent during session initialization to support b2b for redirect checkout

v1.6.6
- Session cancellation added on return url if payment fails.
- On Hold transactions comment showing wrong amount fixed
- Implemented session expiration in 4 hours after initialization.

v1.6.5
- Improved redirect callback handling
- Duplicate emails and comments fixed

v1.6.4
- Fixing request to get session info
- Totals calculation fixed during invoice creation when captured is triggerred.

v1.6.2
- Transactions from Dintero that arrive with status ON_HOLD will get the status Transaction pending in Magento. When the transaction is later approved or denied, the order will be updated in Magento.

v1.6.1
- Scoping fixed

v1.6.0
- Session retrieval fix

v1.5.9.0
- PHP 7.4 Compatibility: Misplaced constructor argument

v1.5.8
- Configuration scope fixed
- Phone number format fixed

v1.5.7
- Add phone_number to billing address and strip it of non-valid characters

v1.5.6
- shipping_address would in some cases be put on the wrong part of the payload sent to server

v1.5.5
- Express checkout buttons were still visible even module was disabled

v1.5.4
- Tax re-recalculation implemented for express checkout
- Product page express checkout button width fixed

v1.5.3
- Versioning fixed

v1.5.2
- Composer Compatibility fixed

v1.5.1
- Express and Embedded checkout added

