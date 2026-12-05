<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Événement Stripe déjà traité (idempotence du webhook).
 * Stripe peut envoyer plusieurs fois le même événement (nouvel essai après un timeout, rejeu manuel...).
 * L'id Stripe (evt_...) est la CLÉ PRIMAIRE : la base refuse de l'enregistrer deux fois.
 */
#[ORM\Entity]
class ProcessedStripeEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $id;

    #[ORM\Column(length: 100)]
    private string $type;

    #[ORM\Column]
    private \DateTimeImmutable $processedAt;

    public function __construct(string $id, string $type)
    {
        $this->id = $id;
        $this->type = $type;
        $this->processedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
