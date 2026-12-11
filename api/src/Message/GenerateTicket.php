<?php

namespace App\Message;

/**
 * « Génère et envoie le billet de cette inscription. » Traité par le worker (RabbitMQ, file async).
 *
 * On transporte l'ID, pas l'entité : le message est sérialisé dans RabbitMQ et peut être traité
 * bien plus tard ; le handler relit l'inscription en base pour avoir son état à jour.
 */
final readonly class GenerateTicket
{
    public function __construct(
        public int $registrationId,
    ) {
    }
}
