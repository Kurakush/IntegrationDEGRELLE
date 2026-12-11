<?php

namespace App\Command;

use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\Repository\RegistrationRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Ticket 3 : dépose un message GenerateTicket pour chaque inscription confirmée (gratuite ou payée)
 * qui n'a pas encore de billet. Sert :
 *  - à tester le worker sans refaire d'inscription,
 *  - de rattrapage si RabbitMQ était en panne au moment de la confirmation.
 *
 *   docker compose exec api php bin/console app:tickets:send-missing
 */
#[AsCommand(name: 'app:tickets:send-missing', description: 'Envoie les billets manquants des inscriptions confirmées')]
final class SendMissingTicketsCommand
{
    public function __construct(
        private readonly RegistrationRepository $registrations,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $missing = $this->registrations->createQueryBuilder('r')
            ->leftJoin('r.ticket', 't')
            ->where('t.id IS NULL')
            ->andWhere('r.status IN (:confirmed)')
            ->setParameter('confirmed', [RegistrationStatus::Confirmed, RegistrationStatus::Paid])
            ->getQuery()
            ->getResult();

        foreach ($missing as $registration) {
            $this->bus->dispatch(new GenerateTicket($registration->getId()));
        }
        $io->success(\sprintf('%d billet(s) à générer : message(s) déposé(s) dans la file async. Le worker s\'en charge.', \count($missing)));

        return Command::SUCCESS;
    }
}
