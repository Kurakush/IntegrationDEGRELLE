<?php

namespace App\Command;

use App\Enum\RegistrationStatus;
use App\Payment\CheckoutStatus;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;
use App\Repository\RegistrationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Ticket 2 : rattrapage des inscriptions « en attente de paiement » trop anciennes,
 * si un webhook n'est jamais arrivé (Stripe CLI arrêtée, API en panne à ce moment-là...).
 *
 * On ne devine pas : on DEMANDE à Stripe l'état réel de chaque session.
 *  - payée     -> l'inscription passe en « payée » (le webhook « completed » avait été perdu)
 *  - expirée   -> l'inscription est supprimée, la place est libérée
 *  - ouverte   -> on ferme la page de paiement chez Stripe, puis on libère la place
 *  - Stripe injoignable -> on ne touche à rien, on réessaiera au prochain passage
 *
 *   docker compose exec api php bin/console app:registrations:expire
 *
 * En production : à lancer régulièrement (cron toutes les 5 minutes, ou Symfony Scheduler).
 */
#[AsCommand(name: 'app:registrations:expire', description: 'Rattrape les paiements perdus et libère les places des paiements abandonnés')]
final class ExpireRegistrationsCommand
{
    public function __construct(
        private readonly RegistrationRepository $registrations,
        private readonly PaymentGateway $paymentGateway,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Âge minimal (en minutes) d\'une inscription en attente pour être vérifiée')] int $minutes = 35,
    ): int {
        $pending = $this->registrations->findPendingPaymentsCreatedBefore(new \DateTimeImmutable("-$minutes minutes"));
        $stats = ['payées (rattrapées)' => 0, 'supprimées' => 0, 'ignorées (Stripe injoignable)' => 0];
        foreach ($pending as $registration) {
            $sessionId = $registration->getStripeSessionId();
            try {
                $status = null === $sessionId ? CheckoutStatus::Expired : $this->paymentGateway->getCheckoutStatus($sessionId);
                if (CheckoutStatus::Open === $status) {
                    // Ferme la page AVANT de libérer la place : sinon l'utilisateur pourrait payer une place rendue
                    $this->paymentGateway->expireCheckout($sessionId);
                    $status = CheckoutStatus::Expired;
                }
            } catch (PaymentUnavailableException $e) {
                $io->warning(\sprintf('Inscription %d : %s', $registration->getId(), $e->getMessage()));
                ++$stats['ignorées (Stripe injoignable)'];
                continue;
            }

            if (CheckoutStatus::Paid === $status) {
                $registration->setStatus(RegistrationStatus::Paid);
                ++$stats['payées (rattrapées)'];
            } else {
                $this->em->remove($registration);
                ++$stats['supprimées'];
            }
        }
        $this->em->flush();
        $io->table(['Résultat', 'Inscriptions'], array_map(null, array_keys($stats), array_values($stats)));
        $io->success(\sprintf('%d inscription(s) en attente depuis plus de %d minutes vérifiée(s) auprès de Stripe.', \count($pending), $minutes));

        return Command::SUCCESS;
    }
}
