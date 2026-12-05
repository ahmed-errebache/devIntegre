<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ticket 2 : webhook Stripe et expiration des paiements abandonnés.
 * Aucun appel à Stripe : on signe nous-mêmes les requêtes avec le secret de test (api/.env.test).
 */
final class StripeWebhookTest extends ApiTestCase
{
    private const SECRET = 'whsec_test';

    public function testInvalidSignatureIsRejected(): void
    {
        $registration = $this->createPendingRegistration();

        $this->sendWebhook($this->completedEvent($registration), secret: 'whsec_pirate');

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(RegistrationStatus::PendingPayment, $this->reload($registration)->getStatus());
    }

    public function testCompletedCheckoutMarksRegistrationAsPaid(): void
    {
        $registration = $this->createPendingRegistration();

        $this->sendWebhook($this->completedEvent($registration));

        $this->assertResponseIsSuccessful();
        $this->assertSame(RegistrationStatus::Paid, $this->reload($registration)->getStatus());
    }

    public function testSameStripeEventIsProcessedOnlyOnce(): void
    {
        $registration = $this->createPendingRegistration();
        $event = $this->completedEvent($registration);

        $this->sendWebhook($event);
        $this->sendWebhook($event); // rejeu, comme « stripe events resend »

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['status' => 'déjà traité']);
    }

    public function testExpiredCheckoutFreesThePlace(): void
    {
        $registration = $this->createPendingRegistration();
        $id = $registration->getId();

        $this->sendWebhook([
            'id' => 'evt_test_'.uniqid(),
            'object' => 'event',
            'type' => 'checkout.session.expired',
            'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'metadata' => ['registration_id' => (string) $id]]],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertNull($this->freshEm()->find(Registration::class, $id));
    }

    public function testExpireCommandDeletesOnlyAbandonedPendingRegistrations(): void
    {
        $abandoned = $this->createPendingRegistration('alice@eventflow.test', '-1 hour')->getId();
        $recent = $this->createPendingRegistration('bob@eventflow.test', '-5 minutes')->getId();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:registrations:expire'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->em->clear();
        $this->assertNull($this->em->find(Registration::class, $abandoned));
        $this->assertNotNull($this->em->find(Registration::class, $recent));
    }

    private function createPendingRegistration(string $email = 'alice@eventflow.test', string $createdAt = 'now'): Registration
    {
        $event = (new Event())
            ->setTitle('Concert test')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setPrice(500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration())
            ->setParticipant($this->createUser($email))
            ->setEvent($event)
            ->setCreatedAt(new \DateTimeImmutable($createdAt))
            ->setStatus(RegistrationStatus::PendingPayment);

        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        return $registration;
    }

    /** @return array<string, mixed> un faux événement Stripe checkout.session.completed */
    private function completedEvent(Registration $registration): array
    {
        return [
            'id' => 'evt_test_'.uniqid(),
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_'.uniqid(),
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'metadata' => ['registration_id' => (string) $registration->getId()],
            ]],
        ];
    }

    /**
     * Signe le contenu exactement comme Stripe : HMAC-SHA256 de « horodatage.contenu » avec le secret whsec_.
     *
     * @param array<string, mixed> $event
     */
    private function sendWebhook(array $event, string $secret = self::SECRET): ResponseInterface
    {
        $payload = json_encode($event, \JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return static::createClient()->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => "t=$timestamp,v1=$signature",
            ],
        ]);
    }

    /** Relit l'inscription depuis la base, après la requête (nouveau kernel, donc nouvel EntityManager). */
    private function reload(Registration $registration): Registration
    {
        return $this->freshEm()->find(Registration::class, $registration->getId());
    }

    private function freshEm(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em;
    }
}
