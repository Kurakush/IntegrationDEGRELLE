<?php

namespace App\Enum;

/**
 * État d'une inscription.
 * Une annulation supprime l'inscription : la place est libérée et l'utilisateur peut se réinscrire.
 */
enum RegistrationStatus: string
{
    /** Inscription validée (événement gratuit, ou payé au ticket 2). */
    case Confirmed = 'confirmed';

    /** Ticket 2 : en attente du paiement Stripe. Compte déjà dans la jauge. */
    case PendingPayment = 'pending_payment';
}
