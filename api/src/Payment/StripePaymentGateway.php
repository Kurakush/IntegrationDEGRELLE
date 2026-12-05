<?php

namespace App\Payment;

use App\Entity\Registration;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Implémentation Stripe Checkout : Stripe héberge la page de paiement (aucune donnée de carte chez nous).
 * Clé secrète : STRIPE_SECRET_KEY dans api/.env.local (jamais commitée).
 */
final class StripePaymentGateway implements PaymentGateway
{
    /** Durée de réservation d'une place payante. Stripe impose au moins 30 minutes. */
    private const SESSION_LIFETIME = 31 * 60;

    public function __construct(
        #[Autowire(env: 'STRIPE_SECRET_KEY')] private readonly string $secretKey,
        #[Autowire(env: 'FRONT_URL')] private readonly string $frontUrl,
    ) {
    }

    public function createCheckout(Registration $registration): CheckoutSession
    {
        $event = $registration->getEvent();
        try {
            $session = $this->client()->checkout->sessions->create([
                'mode' => 'payment',
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $event->getPrice(), // en centimes
                        'product_data' => ['name' => $event->getTitle()],
                    ],
                ]],
                'customer_email' => $registration->getUser()->getEmail(),
                // Pour retrouver l'inscription quand le webhook arrivera
                'client_reference_id' => (string) $registration->getId(),
                'metadata' => ['registration_id' => (string) $registration->getId()],
                'expires_at' => time() + self::SESSION_LIFETIME,
                // Retour vers le front : la page suit l'inscription jusqu'à la confirmation par le webhook
                'success_url' => $this->frontUrl.'/payment/return?status=success&registration='.$registration->getId(),
                'cancel_url' => $this->frontUrl.'/payment/return?status=cancel&registration='.$registration->getId(),
            ], [
                // Si la requête est rejouée (timeout réseau...), Stripe renvoie la MÊME session au lieu d'en créer une 2e.
                // La date de création évite de réutiliser une clé si les ids repartent de 1 (base remise à zéro).
                'idempotency_key' => \sprintf('registration-%d-%s', $registration->getId(), $registration->getCreatedAt()->format('U.u')),
            ]);
        } catch (ApiErrorException $e) {
            throw new PaymentUnavailableException('Stripe a refusé ou n\'a pas répondu : '.$e->getMessage(), previous: $e);
        }

        return new CheckoutSession($session->id, (string) $session->url);
    }

    public function getCheckoutStatus(string $sessionId): CheckoutStatus
    {
        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException $e) {
            throw new PaymentUnavailableException('Impossible de lire la session Stripe : '.$e->getMessage(), previous: $e);
        }

        return match (true) {
            'expired' === $session->status => CheckoutStatus::Expired,
            'complete' === $session->status && 'paid' === $session->payment_status => CheckoutStatus::Paid,
            default => CheckoutStatus::Open, // « open », ou paiement différé pas encore encaissé
        };
    }

    public function expireCheckout(string $sessionId): void
    {
        try {
            $this->client()->checkout->sessions->expire($sessionId);
        } catch (ApiErrorException $e) {
            throw new PaymentUnavailableException('Impossible d\'expirer la session Stripe : '.$e->getMessage(), previous: $e);
        }
    }

    private function client(): StripeClient
    {
        if ('' === $this->secretKey) {
            throw new PaymentUnavailableException('STRIPE_SECRET_KEY n\'est pas configurée (api/.env.local).');
        }

        return new StripeClient($this->secretKey);
    }
}
