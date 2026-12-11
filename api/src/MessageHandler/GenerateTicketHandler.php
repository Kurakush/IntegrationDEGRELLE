<?php

namespace App\MessageHandler;

use App\Entity\Ticket;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\Repository\RegistrationRepository;
use App\Repository\TicketRepository;
use App\Ticket\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

/**
 * Exécuté par le WORKER (docker compose logs -f worker), jamais pendant une requête HTTP.
 *
 * Rejouable sans danger : si le billet existe déjà (nouvel essai, message envoyé deux fois),
 * on réutilise le MÊME billet au lieu d'en créer un second.
 * Si une exception est levée, Messenger retente (retry_strategy de messenger.yaml) puis range le message dans « failed ».
 */
#[AsMessageHandler]
final class GenerateTicketHandler
{
    public function __construct(
        private readonly RegistrationRepository $registrations,
        private readonly TicketRepository $tickets,
        private readonly EntityManagerInterface $em,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->registrations->find($message->registrationId);

        // Annulée ou expirée entre-temps, ou pas encore payée : pas de billet. On ne lève pas d'exception,
        // sinon Messenger retenterait pour rien.
        if (null === $registration || RegistrationStatus::PendingPayment === $registration->getStatus()) {
            $this->logger->info('Pas de billet pour l\'inscription {id} : absente ou non confirmée.', ['id' => $message->registrationId]);

            return;
        }

        // Idempotence : un seul billet par inscription. On le cherche EN BASE (et pas via
        // $registration->getTicket(), qui n'est pas mis à jour en mémoire quand on crée le billet).
        // Si deux workers traitent le même message en même temps, l'index unique refuse le 2e billet :
        // exception, nouvel essai, et ce nouvel essai trouvera le billet existant.
        $ticket = $this->tickets->findOneBy(['registration' => $registration]);
        if (null === $ticket) {
            $ticket = new Ticket($registration);
            $this->em->persist($ticket);
            $this->em->flush();
        }

        $event = $registration->getEvent();
        $pdf = $this->pdfGenerator->generate($ticket);

        // Le mail lui-même passe aussi par la file async (routing de SendEmailMessage dans messenger.yaml) :
        // si Mailpit est en panne, c'est CE message-là qui sera retenté puis rangé dans « failed ».
        $this->mailer->send((new Email())
            ->from('noreply@eventflow.test')
            ->to($registration->getUser()->getEmail())
            ->subject('Votre billet : '.$event->getTitle())
            ->text(\sprintf(
                "Bonjour,\n\nVotre inscription à « %s » est confirmée.\nVotre billet est en pièce jointe : présentez son QR code à l'entrée.\n\nÀ bientôt,\nL'équipe EventFlow",
                $event->getTitle(),
            ))
            ->attach($pdf, 'billet-'.$ticket->getId()->toRfc4122().'.pdf', 'application/pdf'));

        $this->logger->info('Billet {ticket} envoyé pour l\'inscription {id}.', ['ticket' => $ticket->getId()->toRfc4122(), 'id' => $registration->getId()]);
    }
}
