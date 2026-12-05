<?php

namespace App\Payment;

use App\Entity\Registration;

/**
 * Ce dont l'application a besoin pour encaisser un paiement, sans dépendre de Stripe.
 * Avantages : on peut changer de prestataire, et les tests utilisent une fausse implémentation
 * (aucun appel réseau, aucune clé nécessaire).
 */
interface PaymentGateway
{
    /**
     * Crée une page de paiement pour cette inscription.
     *
     * @throws PaymentUnavailableException si le prestataire ne répond pas ou refuse la requête
     */
    public function createCheckout(Registration $registration): CheckoutSession;

    /**
     * Demande au prestataire l'état RÉEL d'une session (utile si un webhook a été perdu).
     *
     * @throws PaymentUnavailableException
     */
    public function getCheckoutStatus(string $sessionId): CheckoutStatus;

    /**
     * Ferme une page de paiement encore ouverte : plus personne ne pourra payer dessus.
     *
     * @throws PaymentUnavailableException
     */
    public function expireCheckout(string $sessionId): void;
}
