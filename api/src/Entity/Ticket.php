<?php

namespace App\Entity;

use App\Repository\TicketRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Billet d'une inscription confirmée (gratuite ou payée).
 *
 * L'identifiant est un UUID v4 : 122 bits aléatoires, impossible à deviner ou à énumérer
 * (contrairement à un id 1, 2, 3...). C'est lui qui est encodé dans le QR code.
 * Un seul billet par inscription : garanti par l'index unique sur registration_id.
 */
#[ORM\Entity(repositoryClass: TicketRepository::class)]
class Ticket
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\OneToOne(inversedBy: 'ticket')]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Registration $registration;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Registration $registration)
    {
        $this->id = Uuid::v4();
        $this->registration = $registration;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRegistration(): Registration
    {
        return $this->registration;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
