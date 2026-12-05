<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Registration>
 */
class RegistrationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Registration::class);
    }

    /** Nombre de places occupées (confirmées + en attente de paiement). */
    public function countForEvent(Event $event): int
    {
        return $this->count(['event' => $event]);
    }

    /**
     * Ticket 2 : inscriptions restées « en attente de paiement » depuis avant $before.
     *
     * @return list<Registration>
     */
    public function findPendingPaymentsCreatedBefore(\DateTimeImmutable $before): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.status = :pending')
            ->andWhere('r.createdAt < :before')
            ->setParameter('pending', RegistrationStatus::PendingPayment)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();
    }
}
