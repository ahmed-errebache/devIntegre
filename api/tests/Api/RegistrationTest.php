<?php

namespace App\Tests\Api;

use App\Entity\Event;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ticket 1 : inscription à un événement avec gestion de la jauge.
 */
final class RegistrationTest extends ApiTestCase
{
    public function testRegistrationIsRefusedWhenEventIsFull(): void
    {
        $event = $this->createEvent(capacity: 1);
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');

        $this->register('alice@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(201);

        $this->register('bob@eventflow.test', $event);
        $this->assertResponseStatusCodeSame(409);
        $this->assertJsonContains(['detail' => 'Événement complet.']);
    }

    public function testUserCannotSeeOthersRegistrations(): void
    {
        $event = $this->createEvent(capacity: 10);
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');

        $bobRegistration = $this->register('bob@eventflow.test', $event)->toArray();

        $alice = $this->createAuthenticatedClient('alice@eventflow.test');
        $alice->request('GET', '/api/registrations');
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['totalItems' => 0]);

        $alice->request('GET', '/api/registrations/'.$bobRegistration['id']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testUserCannotRegisterTwice(): void
    {
        $event = $this->createEvent(capacity: 10);
        $this->createUser('alice@eventflow.test');

        $this->register('alice@eventflow.test', $event);
        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(409);
        $this->assertJsonContains(['detail' => 'Vous êtes déjà inscrit à cet événement.']);
    }

    public function testPastEventRefusesRegistration(): void
    {
        $event = $this->createEvent(capacity: 10, startsAt: '-1 day');
        $this->createUser('alice@eventflow.test');

        $this->register('alice@eventflow.test', $event);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testCancellingFreesThePlace(): void
    {
        $event = $this->createEvent(capacity: 3);
        $this->createUser('alice@eventflow.test');

        $registration = $this->register('alice@eventflow.test', $event)->toArray();

        $alice = $this->createAuthenticatedClient('alice@eventflow.test');
        $alice->request('GET', '/api/events/'.$event->getId());
        $this->assertJsonContains(['remainingPlaces' => 2]);

        $alice->request('DELETE', '/api/registrations/'.$registration['id']);
        $this->assertResponseStatusCodeSame(204);

        $alice->request('GET', '/api/events/'.$event->getId());
        $this->assertJsonContains(['remainingPlaces' => 3]);
    }

    private function createEvent(int $capacity, string $startsAt = '+1 week'): Event
    {
        $event = (new Event())
            ->setTitle('Atelier test')
            ->setLocation('Salle 101')
            ->setCapacity($capacity)
            ->setStartsAt(new \DateTimeImmutable($startsAt));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function register(string $email, Event $event): ResponseInterface
    {
        return $this->createAuthenticatedClient($email)->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
    }
}
