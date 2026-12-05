<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Message\GenerateTicket;
use App\MessageHandler\GenerateTicketHandler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Ticket 3 : billet PDF + QR code envoyé par mail, en asynchrone.
 * En test, le transport « async » est in-memory:// (voir messenger.yaml) : les messages sont gardés
 * en mémoire au lieu de partir dans RabbitMQ, et on peut vérifier ce qui a été déposé.
 */
final class TicketTest extends ApiTestCase
{
    public function testFreeRegistrationDispatchesGenerateTicket(): void
    {
        $event = $this->createEvent();
        $this->createUser('alice@eventflow.test');

        $response = $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
        $this->assertResponseStatusCodeSame(201);

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $transport->getSent());
        $ticketMessages = array_values(array_filter($messages, static fn ($m) => $m instanceof GenerateTicket));

        $this->assertCount(1, $ticketMessages, 'La requête HTTP dépose le message, elle ne génère pas le PDF.');
        $this->assertSame($response->toArray()['id'], $ticketMessages[0]->registrationId);
    }

    public function testHandlerSendsAPdfTicketByMail(): void
    {
        $registration = $this->createConfirmedRegistration('alice@eventflow.test');

        $this->handler()(new GenerateTicket($registration->getId()));

        $this->assertQueuedEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'To', 'alice@eventflow.test');
        $this->assertEmailAttachmentCount($email, 1);

        $pdf = $email->getAttachments()[0]->getBody();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, \strlen($pdf));

        $this->em->clear();
        $ticket = $this->em->find(Registration::class, $registration->getId())->getTicket();
        $this->assertNotNull($ticket?->getSentAt());
    }

    public function testHandlerIsIdempotent(): void
    {
        $registration = $this->createConfirmedRegistration('alice@eventflow.test');

        $this->handler()(new GenerateTicket($registration->getId()));
        $this->handler()(new GenerateTicket($registration->getId())); // retraitement

        $this->assertQueuedEmailCount(1);
    }

    public function testUserCannotDownloadSomeoneElsesTicket(): void
    {
        $registration = $this->createConfirmedRegistration('alice@eventflow.test');
        $this->handler()(new GenerateTicket($registration->getId()));
        $this->createUser('bob@eventflow.test');

        $this->createAuthenticatedClient('bob@eventflow.test')->request('GET', '/api/registrations/'.$registration->getId().'/ticket');
        $this->assertResponseStatusCodeSame(403);

        $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/registrations/'.$registration->getId().'/ticket');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    private function handler(): GenerateTicketHandler
    {
        return static::getContainer()->get(GenerateTicketHandler::class);
    }

    private function createEvent(): Event
    {
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function createConfirmedRegistration(string $email): Registration
    {
        $registration = (new Registration())
            ->setParticipant($this->createUser($email))
            ->setEvent($this->createEvent())
            ->setCreatedAt(new \DateTimeImmutable())
            ->setStatus(RegistrationStatus::Confirmed);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }
}
