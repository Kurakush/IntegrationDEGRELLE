<?php

namespace App\Dto;

use App\Entity\Event;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps de POST /api/registrations : {"event": "/api/events/3"}.
 * Le client choisit seulement l'événement : l'utilisateur est celui du JWT, jamais celui du JSON.
 */
final class RegistrationInput
{
    #[Assert\NotNull(message: 'Choisissez un événement.')]
    public ?Event $event = null;
}
