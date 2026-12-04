<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\RegistrationInput;
use App\Entity\Registration;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * POST /api/registrations : applique les règles métier avant d'enregistrer l'inscription.
 * Étape 3 : on ajoutera la transaction + le verrou pour la concurrence.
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

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux requêtes du même utilisateur en même temps : la base a refusé la seconde.
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        }
        return $registration;
    }
}