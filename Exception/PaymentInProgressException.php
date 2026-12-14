<?php

namespace Dintero\Checkout\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * The outcome of the payment is still open: another request is processing the same order and did not finish in
 * time, or the shopper returned without the cart the payment was made for and the callback has to decide, or the
 * payment belongs to another store and the callback of that store has to decide, or the payment was not made in a
 * Dintero session of the order.
 *
 * Deliberately not a PaymentException: nothing is decided about the payment, so callbacks must fail
 * and be retried by Dintero, and the shopper must not be told that the payment failed.
 */
class PaymentInProgressException extends LocalizedException
{

}
