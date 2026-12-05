<?php

namespace App\Payment;

/** Le prestataire de paiement est injoignable, refuse la requête ou n'est pas configuré. */
final class PaymentUnavailableException extends \RuntimeException
{
}
