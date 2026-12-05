<?php

namespace App\Payment;

/** État d'une session de paiement, tel que le prestataire le voit. */
enum CheckoutStatus
{
    /** Page de paiement encore ouverte : l'utilisateur peut encore payer. */
    case Open;

    /** Paiement encaissé. */
    case Paid;

    /** Session fermée sans paiement. */
    case Expired;
}
