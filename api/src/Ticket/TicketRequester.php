<?php

namespace App\Ticket;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dépose la demande de billet dans RabbitMQ. Utilisé par l'inscription gratuite, le webhook Stripe
 * et la commande app:tickets:send-missing.
 *
 * Choix si RabbitMQ est en panne : l'inscription RESTE valide (l'utilisateur a payé ou a sa place),
 * on journalise l'erreur, et la commande app:tickets:send-missing (lancée toutes les 5 minutes par le
 * service « scheduler ») redemande le billet dès que RabbitMQ est revenu. Aucun billet n'est perdu.
 */
final class TicketRequester
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return bool false si RabbitMQ est injoignable (le billet sera redemandé plus tard) */
    public function request(Registration $registration): bool
    {
        try {
            $this->bus->dispatch(new GenerateTicket($registration->getId()));

            return true;
        } catch (TransportException $e) {
            $this->logger->error('RabbitMQ injoignable : billet {id} redemandé plus tard par app:tickets:send-missing.', [
                'id' => $registration->getId(),
                'exception' => $e,
            ]);

            return false;
        }
    }
}
