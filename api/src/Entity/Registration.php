<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Dto\RegistrationInput;
use App\Enum\RegistrationStatus;
use App\Repository\RegistrationRepository;
use App\State\RegistrationProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Inscription d'un utilisateur à un événement.
 * La contrainte d'unicité (user, event) garantit « pas de doublon » au niveau de la BASE,
 * même si deux requêtes identiques arrivent en même temps.
 */
#[ORM\Entity(repositoryClass: RegistrationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_registration_user_event', columns: ['user_id', 'event_id'])]
#[ApiResource(
    operations: [
        // Filtrée sur l'utilisateur connecté par App\Doctrine\CurrentUserRegistrationExtension
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('ROLE_USER') and object.getUser() == user"),
        new Post(security: "is_granted('ROLE_USER')", input: RegistrationInput::class, processor: RegistrationProcessor::class),
        // Annuler = supprimer : la place est libérée.
        // Ticket 2 : pas d'annulation en ligne d'une inscription PAYÉE (le remboursement n'est pas géré).
        new Delete(
            security: "is_granted('ROLE_USER') and object.getUser() == user and object.getStatus().value != 'paid'",
            securityMessage: 'Une inscription payée ne peut pas être annulée en ligne : contactez l’organisateur pour un remboursement.',
        ),
    ],
    normalizationContext: ['groups' => ['registration:read']],
    order: ['createdAt' => 'DESC'],
)]
class Registration
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups(['registration:read'])]
    private Event $event;

    #[ORM\Column(length: 20, enumType: RegistrationStatus::class)]
    #[Groups(['registration:read'])]
    private RegistrationStatus $status;

    #[ORM\Column]
    #[Groups(['registration:read'])]
    private \DateTimeImmutable $createdAt;

    /**
     * Ticket 2 : id de la session Stripe Checkout (cs_test_...), pour retrouver l'inscription
     * quand le webhook arrive. Unique : une session = une inscription. Non exposé dans l'API.
     */
    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $stripeSessionId = null;

    /**
     * Ticket 2 : URL de la page de paiement Stripe, tant que l'inscription attend son paiement.
     * Enregistrée en base pour que l'utilisateur puisse reprendre le paiement plus tard (bouton « Payer »).
     * Effacée dès que l'inscription n'est plus en attente (voir setStatus()).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['registration:read'])]
    private ?string $checkoutUrl = null;

    /**
     * Ticket 3 : billet créé par le worker une fois l'inscription confirmée (null avant).
     * Côté « inverse » de la relation : la colonne registration_id est dans la table ticket.
     */
    #[ORM\OneToOne(mappedBy: 'registration')]
    private ?Ticket $ticket = null;

    public function __construct(User $user, Event $event, RegistrationStatus $status = RegistrationStatus::Confirmed)
    {
        $this->user = $user;
        $this->event = $event;
        $this->status = $status;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function setStatus(RegistrationStatus $status): static
    {
        $this->status = $status;
        // Payée (ou confirmée) : la page de paiement n'a plus de raison d'être proposée
        if (RegistrationStatus::PendingPayment !== $status) {
            $this->checkoutUrl = null;
        }

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStripeSessionId(): ?string
    {
        return $this->stripeSessionId;
    }

    public function setStripeSessionId(?string $stripeSessionId): static
    {
        $this->stripeSessionId = $stripeSessionId;

        return $this;
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function setCheckoutUrl(?string $checkoutUrl): static
    {
        $this->checkoutUrl = $checkoutUrl;

        return $this;
    }

    public function getTicket(): ?Ticket
    {
        return $this->ticket;
    }
}
