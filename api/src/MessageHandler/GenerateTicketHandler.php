<?php

namespace App\MessageHandler;

use App\Entity\Registration;
use App\Entity\Ticket;
use App\Message\GenerateTicket;
use App\Ticket\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

/**
 * Exécuté par le WORKER (jamais pendant une requête HTTP) : crée le billet, génère le PDF, envoie le mail.
 *
 * Idempotent : si le message est traité deux fois (nouvelle tentative, webhook rejoué, commande
 * app:tickets:send-missing), le participant ne reçoit qu'un seul billet.
 */
#[AsMessageHandler]
final class GenerateTicketHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->em->find(Registration::class, $message->registrationId);
        if (null === $registration || !$registration->isConfirmed()) {
            // Annulée ou expirée entre-temps : plus de billet à envoyer
            $this->logger->info('Billet non généré : inscription {id} absente ou non confirmée.', ['id' => $message->registrationId]);

            return;
        }

        // Requête explicite plutôt que $registration->getTicket() : le worker garde le même
        // EntityManager d'un message à l'autre, le côté inverse de la relation pourrait être périmé.
        $ticket = $this->em->getRepository(Ticket::class)->findOneBy(['registration' => $registration]);
        if (null !== $ticket?->getSentAt()) {
            return; // déjà envoyé : rejeu sans effet
        }

        if (null === $ticket) {
            // Même code de billet à chaque tentative : il est créé une fois, puis réutilisé
            $ticket = new Ticket($registration);
            $this->em->persist($ticket);
            $this->em->flush();
        }

        $event = $registration->getEvent();
        $pdf = $this->pdfGenerator->generate($ticket);

        // Le mail repasse lui aussi par RabbitMQ (SendEmailMessage). Si le SMTP est en panne, c'est
        // ce message-là qui est retenté puis rangé dans la file « failed » : le billet n'est pas régénéré.
        $this->mailer->send((new Email())
            ->from('billetterie@eventflow.test')
            ->to($registration->getParticipant()->getEmail())
            ->subject('Votre billet : '.$event->getTitle())
            ->text(\sprintf(
                "Bonjour,\n\nVotre inscription à « %s » est confirmée.\nVotre billet est en pièce jointe : présentez son QR code à l'entrée.\n\nÀ bientôt !",
                $event->getTitle(),
            ))
            ->attach($pdf, 'billet-'.$ticket->getCode()->toRfc4122().'.pdf', 'application/pdf'));

        $ticket->markAsSent();
        $this->em->flush();
    }
}
