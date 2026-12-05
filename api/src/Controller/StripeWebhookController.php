<?php

namespace App\Controller;

use App\Entity\ProcessedStripeEvent;
use App\Enum\RegistrationStatus;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/webhooks/stripe : Stripe nous prévient qu'un paiement a abouti.
 *
 * C'est la SEULE source de vérité du paiement : la success_url peut être ouverte par n'importe qui,
 * alors que ce message est signé par Stripe avec STRIPE_WEBHOOK_SECRET.
 * Route publique (pas de JWT, voir security.yaml) : la signature remplace l'authentification.
 */
final class StripeWebhookController
{
    public function __construct(
        #[Autowire(env: 'STRIPE_WEBHOOK_SECRET')] private readonly string $webhookSecret,
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrations,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ('' === $this->webhookSecret) {
            $this->logger->critical('STRIPE_WEBHOOK_SECRET n\'est pas configuré (api/.env.local) : webhook refusé.');

            // 500 : Stripe réessaiera plus tard, une fois le secret configuré
            return new Response('Webhook non configuré', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // 1. Authenticité : le corps BRUT doit correspondre à la signature (HMAC SHA-256 + horodatage)
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->headers->get('Stripe-Signature'),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|\UnexpectedValueException $e) {
            $this->logger->warning('Webhook Stripe rejeté : {message}', ['message' => $e->getMessage()]);

            return new Response('Signature invalide', Response::HTTP_BAD_REQUEST);
        }

        // 2. Idempotence : événement déjà traité ? On accuse réception sans rien refaire.
        if (null !== $this->em->find(ProcessedStripeEvent::class, $event->id)) {
            $this->logger->info('Webhook Stripe {id} déjà traité : ignoré.', ['id' => $event->id]);

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        // 3. Traitement + marquage « traité » dans UNE transaction : si le traitement échoue,
        //    l'événement n'est pas marqué et le prochain envoi de Stripe le rejouera.
        try {
            $this->em->wrapInTransaction(function () use ($event): void {
                $this->em->persist(new ProcessedStripeEvent($event->id, $event->type));
                $this->handle($event);
            });
        } catch (UniqueConstraintViolationException) {
            // Deux envois du même événement traités EN MÊME TEMPS : la clé primaire a refusé le second.
            $this->logger->info('Webhook Stripe {id} traité en parallèle : doublon ignoré.', ['id' => $event->id]);
        }

        // 4. Réponse rapide (2xx) : sinon Stripe considère l'envoi comme raté et recommence
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function handle(Event $event): void
    {
        match ($event->type) {
            'checkout.session.completed' => $this->onCheckoutCompleted($event->data->object),
            'checkout.session.expired' => $this->onCheckoutExpired($event->data->object),
            default => null, // événement non utilisé : accusé de réception quand même
        };
    }

    private function onCheckoutCompleted(Session $session): void
    {
        $registration = $this->registrations->findOneBy(['stripeSessionId' => $session->id]);
        if (null === $registration) {
            $this->logger->warning('Paiement reçu pour une session inconnue : {session}', ['session' => $session->id]);

            return;
        }

        // « paid » : carte débitée. (Certains moyens de paiement différés arrivent en « unpaid ».)
        if ('paid' === $session->payment_status) {
            $registration->setStatus(RegistrationStatus::Paid);
            $this->logger->info('Inscription {id} payée.', ['id' => $registration->getId()]);
        }
    }

    /** Session expirée sans paiement (31 min, voir StripePaymentGateway) : on libère la place. */
    private function onCheckoutExpired(Session $session): void
    {
        $registration = $this->registrations->findOneBy(['stripeSessionId' => $session->id]);
        // Déjà annulée par l'utilisateur, ou déjà libérée par app:registrations:expire : rien à faire.
        // Et on ne touche JAMAIS à une inscription payée.
        if (null === $registration || RegistrationStatus::PendingPayment !== $registration->getStatus()) {
            return;
        }
        $this->em->remove($registration);
        $this->logger->info('Session expirée : inscription {id} supprimée, place libérée.', ['id' => $registration->getId()]);
    }
}
