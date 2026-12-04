<?php

namespace App\Enum;

/**
 * État d'une inscription.
 * Une annulation supprime l'inscription : la place est libérée et l'utilisateur peut se réinscrire.
 */
enum RegistrationStatus: string
{
    /** Inscription validée sans paiement (événement gratuit). */
    case Confirmed = 'confirmed';

    /** Ticket 2 : en attente du paiement Stripe. Compte déjà dans la jauge. */
    case PendingPayment = 'pending_payment';

    /** Ticket 2 : paiement confirmé par le webhook Stripe (jamais par le navigateur). */
    case Paid = 'paid';
}
