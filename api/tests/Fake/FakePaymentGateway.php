<?php

namespace App\Tests\Fake;

use App\Entity\Registration;
use App\Payment\CheckoutSession;
use App\Payment\CheckoutStatus;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;

/**
 * Fausse passerelle de paiement pour les tests : aucun appel réseau, aucune clé Stripe.
 * Branchée à la place de StripePaymentGateway dans config/services.yaml (when@test).
 */
final class FakePaymentGateway implements PaymentGateway
{
    /** Simule une panne de Stripe. */
    public bool $down = false;

    /** @var array<string, CheckoutStatus> état de chaque session, par id */
    public array $statuses = [];

    /** @var list<string> sessions fermées via expireCheckout() */
    public array $expired = [];

    public function createCheckout(Registration $registration): CheckoutSession
    {
        $this->failIfDown();
        $id = 'cs_test_fake_'.$registration->getId();
        $this->statuses[$id] = CheckoutStatus::Open;

        return new CheckoutSession($id, 'https://checkout.stripe.com/c/pay/'.$id);
    }

    public function getCheckoutStatus(string $sessionId): CheckoutStatus
    {
        $this->failIfDown();

        return $this->statuses[$sessionId] ?? CheckoutStatus::Expired;
    }

    public function expireCheckout(string $sessionId): void
    {
        $this->failIfDown();
        $this->expired[] = $sessionId;
        $this->statuses[$sessionId] = CheckoutStatus::Expired;
    }

    private function failIfDown(): void
    {
        if ($this->down) {
            throw new PaymentUnavailableException('Stripe est en panne (simulation).');
        }
    }
}
