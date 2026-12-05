<?php

namespace App\Controller;

use App\Entity\ProcessedStripeEvent;
use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Ticket\TicketRequester;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Event as StripeEvent;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeObject;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/webhooks/stripe : Stripe nous prévient, serveur à serveur, qu'un paiement a abouti ou expiré.
 *
 * - Public (pas de JWT, voir security.yaml) MAIS la signature est vérifiée : sans elle, n'importe qui
 *   pourrait envoyer « paiement réussi » et obtenir une place gratuite.
 * - Idempotent : Stripe peut livrer plusieurs fois le même événement, on ne le traite qu'une fois.
 * - Rapide : on met juste à jour la base. Le billet PDF + mail part en asynchrone (ticket 3).
 */
final class StripeWebhookController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly TicketRequester $ticketRequester,
        #[Autowire(env: 'STRIPE_WEBHOOK_SECRET')]
        private readonly string $webhookSecret,
    ) {
    }

    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        // 1. Signature : Stripe signe le contenu brut avec notre secret whsec_ (HMAC-SHA256 + horodatage)
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->headers->get('Stripe-Signature'),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|\UnexpectedValueException) {
            return new JsonResponse(['error' => 'Signature invalide.'], 400);
        }

        // 2. Idempotence + traitement dans la même transaction : tout ou rien
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $this->em->persist(new ProcessedStripeEvent($event->id, $event->type));
            $this->em->flush(); // échoue si cet evt_... a déjà été enregistré

            $paidRegistration = $this->handle($event);

            $this->em->flush();
            $conn->commit();
        } catch (UniqueConstraintViolationException) {
            $conn->isTransactionActive() && $conn->rollBack();

            // Déjà traité : on répond 200 pour que Stripe arrête de le renvoyer
            return new JsonResponse(['status' => 'déjà traité']);
        } catch (\Throwable $e) {
            $conn->isTransactionActive() && $conn->rollBack();
            throw $e; // 500 : Stripe réessaiera plus tard, ce qui est le comportement voulu
        }

        // 3. Billet PDF + mail : déposé dans RabbitMQ APRÈS le commit (le worker doit voir « payée »).
        // Le webhook répond donc en quelques millisecondes, quel que soit le temps de génération du PDF.
        if ($paidRegistration) {
            $this->ticketRequester->request($paidRegistration);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    /** @return Registration|null l'inscription qui vient d'être payée, pour envoyer son billet */
    private function handle(StripeEvent $event): ?Registration
    {
        /** @var StripeObject $session */
        $session = $event->data->object;

        return match ($event->type) {
            'checkout.session.completed' => $this->onPaid($session),
            'checkout.session.expired' => $this->onExpired($session),
            default => null, // on ignore les autres types
        };
    }

    /** Paiement réussi : l'inscription passe à « payée ». */
    private function onPaid(StripeObject $session): ?Registration
    {
        $registration = $this->findRegistration($session);
        if (!$registration || RegistrationStatus::PendingPayment !== $registration->getStatus()) {
            return null;
        }
        if ('paid' !== $session['payment_status']) {
            return null; // moyen de paiement différé : on attendra la confirmation
        }

        return $registration->setStatus(RegistrationStatus::Paid);
    }

    /** Session expirée sans paiement : on supprime l'inscription, la place est libérée. */
    private function onExpired(StripeObject $session): null
    {
        $registration = $this->findRegistration($session);
        if ($registration && RegistrationStatus::PendingPayment === $registration->getStatus()) {
            $this->em->remove($registration);
        }

        return null;
    }

    private function findRegistration(StripeObject $session): ?Registration
    {
        $id = $session['metadata']['registration_id'] ?? $session['client_reference_id'] ?? null;
        if (null === $id) {
            // Ex. « stripe trigger » : session de test qui ne correspond à aucune de nos inscriptions
            $this->logger->info('Webhook Stripe sans registration_id, ignoré.', ['session' => $session['id'] ?? null]);

            return null;
        }

        return $this->em->find(Registration::class, (int) $id);
    }
}
