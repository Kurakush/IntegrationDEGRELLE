<?php

namespace App\Payment;

/** Session de paiement créée chez le prestataire : son identifiant et l'URL où envoyer l'utilisateur. */
final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
