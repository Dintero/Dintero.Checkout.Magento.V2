<?php
namespace Dintero\Checkout\Exception;

/**
 * No order could be created for a paid Dintero transaction: the payment was voided at Dintero
 * or handed to an admin for a manual refund. Callers treat it as handled (no callback retry).
 */
class PaymentReleasedException extends PaymentException
{

}
