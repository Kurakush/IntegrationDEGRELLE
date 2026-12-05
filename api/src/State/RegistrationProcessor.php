<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\RegistrationInput;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Enum\RegistrationStatus;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /api/registrations : applique les règles métier avant d'enregistrer l'inscription.
 *
 * Concurrence : tout se passe dans UNE transaction, et la ligne de l'événement est verrouillée
 * (SELECT ... FOR UPDATE). Deux inscriptions sur le même événement passent donc l'une APRÈS l'autre :
 * la seconde attend le COMMIT de la première, puis compte les places avec les données à jour.
 *
 * Ticket 2 : pour un événement payant, la place est réservée (« en attente de paiement »),
 * PUIS on crée la session Stripe, en dehors de la transaction.
 *
 * @implements ProcessorInterface<RegistrationInput, Registration>
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrations,
        private readonly Security $security,
        private readonly PaymentGateway $paymentGateway,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }
        /** @var RegistrationInput $data */
        $registration = $this->reservePlace($user, $data->event);
        if (RegistrationStatus::PendingPayment === $registration->getStatus()) {
            $this->startPayment($registration);
        }

        return $registration;
    }

    /** Étape 1 (ticket 1) : vérifie les règles et réserve la place, sous verrou. */
    private function reservePlace(User $user, Event $event): Registration
    {
        try {
            // BEGIN ... COMMIT (ROLLBACK automatique si une exception est levée)
            return $this->em->wrapInTransaction(function () use ($user, $event): Registration {
                // SELECT ... FROM event WHERE id = ? FOR UPDATE
                // Les autres requêtes sur CET événement attendent ici la fin de notre transaction.
                $this->em->refresh($event, LockMode::PESSIMISTIC_WRITE);
                if ($event->getStartsAt() <= new \DateTimeImmutable()) {
                    throw new UnprocessableEntityHttpException('Cet événement est passé : les inscriptions sont closes.');
                }
                if (null !== $this->registrations->findOneBy(['user' => $user, 'event' => $event])) {
                    throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
                }
                if ($this->registrations->countForEvent($event) >= $event->getCapacity()) {
                    throw new ConflictHttpException('Cet événement est complet.');
                }
                // Gratuit : confirmé tout de suite. Payant : place bloquée en attendant le paiement.
                $status = $event->getPrice() > 0 ? RegistrationStatus::PendingPayment : RegistrationStatus::Confirmed;
                $registration = new Registration($user, $event, $status);
                $this->em->persist($registration);

                return $registration; // flush + COMMIT faits par wrapInTransaction()
            });
        } catch (UniqueConstraintViolationException) {
            // Dernier filet de sécurité : la contrainte d'unicité de la base a refusé un doublon.
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }
    }

    /**
     * Étape 2 (ticket 2) : crée la page de paiement Stripe.
     * Volontairement APRÈS le COMMIT : un appel réseau peut prendre plusieurs secondes,
     * on ne garde pas le verrou de l'événement pendant ce temps.
     */
    private function startPayment(Registration $registration): void
    {
        try {
            $checkout = $this->paymentGateway->createCheckout($registration);
        } catch (PaymentUnavailableException $e) {
            // Stripe indisponible : on libère la place (sinon elle resterait bloquée pour rien)
            // et l'utilisateur pourra réessayer.
            $this->logger->error('Paiement indisponible : {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $this->em->remove($registration);
            $this->em->flush();
            throw new ServiceUnavailableHttpException(30, 'Le paiement est momentanément indisponible. Réessayez dans quelques instants.', $e);
        }
        $registration->setStripeSessionId($checkout->id);
        $registration->setCheckoutUrl($checkout->url);
        $this->em->flush();
    }
}
