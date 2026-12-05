<?php

namespace App\Message;

/**
 * « Génère et envoie le billet de l'inscription n° X ».
 * On transporte l'id, pas l'entité : le message est sérialisé dans RabbitMQ, et le worker
 * doit relire l'état à jour en base (l'inscription a pu être annulée entre-temps).
 */
final readonly class GenerateTicket
{
    public function __construct(public int $registrationId)
    {
    }
}
