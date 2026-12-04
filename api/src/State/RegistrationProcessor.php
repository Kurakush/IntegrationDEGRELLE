<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\RegistrationInput;
use App\Entity\Registration;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /api/registrations : applique les règles métier avant d'enregistrer l'inscription.
 *
 * Concurrence : tout se passe dans UNE transaction, et la ligne de l'événement est verrouillée
 * (SELECT ... FOR UPDATE). Deux inscriptions sur le même événement passent donc l'une APRÈS l'autre :
 * la seconde attend le COMMIT de la première, puis compte les places avec les données à jour.
 *
 * @implements ProcessorInterface<RegistrationInput, Registration>
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistrationRepository $registrations,
        private readonly Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }
        /** @var RegistrationInput $data */
        $event = $data->event;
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
                $registration = new Registration($user, $event);
                $this->em->persist($registration);

                return $registration; // flush + COMMIT faits par wrapInTransaction()
            });
        } catch (UniqueConstraintViolationException) {
            // Dernier filet de sécurité : la contrainte d'unicité de la base a refusé un doublon.
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }
    }
}
