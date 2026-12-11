<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Entity\User;
use App\Enum\RegistrationStatus;
use App\Payment\CheckoutStatus;
use App\Tests\Fake\FakePaymentGateway;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ticket 2 : paiement Stripe. Stripe est remplacé par App\Tests\Fake\FakePaymentGateway,
 * et les webhooks sont signés ici avec le secret de test (voir phpunit.dist.xml).
 */
final class PaymentTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_secret';

    public function testPaidEventCreatesAPendingRegistrationWithACheckoutUrl(): void
    {
        $event = $this->createPaidEvent();
        $this->createUser('alice@eventflow.test');
        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $response = $client->request('POST', '/api/registrations', ['json' => ['event' => '/api/events/'.$event->getId()]]);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('pending_payment', $response->toArray()['status']);
        $this->assertStringStartsWith('https://checkout.stripe.com/', $response->toArray()['checkoutUrl']);
        // La place est bloquée pendant le paiement
        $this->assertSame(9, $client->request('GET', '/api/events/'.$event->getId())->toArray()['remainingPlaces']);
    }

    public function testStripeDownReturns503AndDoesNotKeepThePlace(): void
    {
        $event = $this->createPaidEvent();
        $this->createUser('alice@eventflow.test');
        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->disableReboot(); // garde le même conteneur : la panne simulée reste active pour la requête
        static::getContainer()->get(FakePaymentGateway::class)->down = true;
        $response = $client->request('POST', '/api/registrations', ['json' => ['event' => '/api/events/'.$event->getId()]]);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(
            'Le paiement est momentanément indisponible. Réessayez dans quelques instants.',
            $response->toArray(false)['detail'],
        );
        $this->assertSame(0, $this->freshEm()->getRepository(Registration::class)->count([]));
    }

    public function testWebhookWithInvalidSignatureIsRejected(): void
    {
        $registration = $this->createPendingRegistration('cs_test_123');
        $payload = $this->stripeEvent('evt_1', 'checkout.session.completed', 'cs_test_123');
        $response = static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Stripe-Signature' => 't='.time().',v1='.str_repeat('0', 64)],
        ]);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(RegistrationStatus::PendingPayment, $this->reload($registration)->getStatus());
    }

    public function testValidWebhookMarksTheRegistrationAsPaid(): void
    {
        $registration = $this->createPendingRegistration('cs_test_123');
        $response = $this->sendWebhook($this->stripeEvent('evt_1', 'checkout.session.completed', 'cs_test_123'));
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(RegistrationStatus::Paid, $this->reload($registration)->getStatus());
    }

    public function testTheSameWebhookIsProcessedOnlyOnce(): void
    {
        $registration = $this->createPendingRegistration('cs_test_123');
        $payload = $this->stripeEvent('evt_1', 'checkout.session.completed', 'cs_test_123');
        $this->sendWebhook($payload);
        // On remet l'inscription en attente : si l'événement était retraité, elle repasserait en « payée »
        $em = $this->freshEm();
        $em->find(Registration::class, $registration->getId())->setStatus(RegistrationStatus::PendingPayment);
        $em->flush();
        $response = $this->sendWebhook($payload);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(RegistrationStatus::PendingPayment, $this->reload($registration)->getStatus());
        $this->assertSame(1, $this->freshEm()->getRepository(ProcessedStripeEvent::class)->count([]));
    }

    public function testExpiredWebhookFreesThePlace(): void
    {
        $this->createPendingRegistration('cs_test_123');
        $this->sendWebhook($this->stripeEvent('evt_1', 'checkout.session.expired', 'cs_test_123'));
        $this->assertSame(0, $this->freshEm()->getRepository(Registration::class)->count([]));
    }

    public function testPaidRegistrationCannotBeCancelled(): void
    {
        $registration = $this->createPendingRegistration('cs_test_123', 'alice@eventflow.test');
        $this->sendWebhook($this->stripeEvent('evt_1', 'checkout.session.completed', 'cs_test_123'));
        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('DELETE', '/api/registrations/'.$registration->getId());
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(RegistrationStatus::Paid, $this->reload($registration)->getStatus());
    }

    public function testExpireCommandRecoversLostPaymentsAndReleasesAbandonedPlaces(): void
    {
        // On garde les ids : Doctrine remet à null l'id d'une entité supprimée
        $lostId = $this->createPendingRegistration('cs_paid', 'lost@eventflow.test', '-1 hour')->getId();
        $openId = $this->createPendingRegistration('cs_open', 'open@eventflow.test', '-1 hour')->getId();
        $recentId = $this->createPendingRegistration('cs_recent', 'recent@eventflow.test', '-1 minute')->getId();
        $stripe = static::getContainer()->get(FakePaymentGateway::class);
        $stripe->statuses = ['cs_paid' => CheckoutStatus::Paid, 'cs_open' => CheckoutStatus::Open, 'cs_recent' => CheckoutStatus::Open];
        $command = new CommandTester((new Application(static::$kernel))->find('app:registrations:expire'));
        $this->assertSame(0, $command->execute([]));
        $em = $this->freshEm();
        // Payée chez Stripe mais webhook perdu : rattrapée
        $this->assertSame(RegistrationStatus::Paid, $em->find(Registration::class, $lostId)->getStatus());
        // Page encore ouverte et trop ancienne : fermée chez Stripe, puis place libérée
        $this->assertNull($em->find(Registration::class, $openId));
        $this->assertSame(['cs_open'], $stripe->expired);
        // Paiement en cours : on n'y touche pas
        $this->assertSame(RegistrationStatus::PendingPayment, $em->find(Registration::class, $recentId)->getStatus());
    }

    private function createPaidEvent(int $capacity = 10): Event
    {
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Amphi A')
            ->setCapacity($capacity)
            ->setPrice(800)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    /** Inscription « en attente de paiement » liée à une session Stripe, créée directement en base. */
    private function createPendingRegistration(string $sessionId, string $email = 'alice@eventflow.test', string $createdAt = 'now'): Registration
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]) ?? $this->createUser($email);
        $event = $this->em->getRepository(Event::class)->findOneBy([]) ?? $this->createPaidEvent();
        $registration = new Registration($user, $event, RegistrationStatus::PendingPayment);
        $registration->setStripeSessionId($sessionId);
        // Pas de setter pour createdAt (elle ne change jamais) : on la force pour simuler une inscription ancienne
        (new \ReflectionProperty(Registration::class, 'createdAt'))->setValue($registration, new \DateTimeImmutable($createdAt));
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }

    /** Corps JSON d'un événement Stripe, comme Stripe l'envoie. */
    private function stripeEvent(string $id, string $type, string $sessionId): string
    {
        return json_encode([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'status' => 'checkout.session.completed' === $type ? 'complete' : 'expired',
                'payment_status' => 'checkout.session.completed' === $type ? 'paid' : 'unpaid',
            ]],
        ], \JSON_THROW_ON_ERROR);
    }

    /** Envoie le webhook signé exactement comme Stripe : HMAC SHA-256 de « horodatage.corps ». */
    private function sendWebhook(string $payload): ResponseInterface
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        return static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Stripe-Signature' => "t=$timestamp,v1=$signature", 'Content-Type' => 'application/json'],
        ]);
    }

    /** EntityManager vidé : relit les données en base plutôt que les objets gardés en mémoire. */
    private function freshEm(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em;
    }

    private function reload(Registration $registration): Registration
    {
        return $this->freshEm()->find(Registration::class, $registration->getId());
    }

    public function testPendingRegistrationKeepsItsCheckoutUrlUntilPaid(): void
    {
        $event = $this->createPaidEvent();
        $this->createUser('alice@eventflow.test');
        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $registration = $client->request('POST', '/api/registrations', ['json' => ['event' => '/api/events/'.$event->getId()]])->toArray();

        // Plus tard (page rechargée) : l'URL de paiement est toujours là, pour le bouton « Payer »
        $mine = $client->request('GET', '/api/registrations')->toArray()['member'][0];
        $this->assertSame($registration['checkoutUrl'], $mine['checkoutUrl']);

        // Une fois payée, elle disparaît
        $this->sendWebhook($this->stripeEvent('evt_1', 'checkout.session.completed', 'cs_test_fake_'.$registration['id']));
        $this->assertNull($this->freshEm()->find(Registration::class, $registration['id'])->getCheckoutUrl());
    }
}
