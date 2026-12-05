<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Enum\RegistrationStatus;
use App\Payment\PaymentGateway;
use App\Payment\PaymentUnavailableException;
use App\Ticket\TicketRequester;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Inscription à un événement, sûre face aux requêtes simultanées.
 *
 * Étape 1 : réserver la place (transaction courte, verrou sur l'événement)
 *   1. BEGIN
 *   2. SELECT ... FROM event WHERE id = ? FOR UPDATE   (les autres requêtes attendent ici)
 *   3. SELECT COUNT(*) FROM registration WHERE event_id = ?
 *   4. INSERT INTO registration ...
 *   5. COMMIT                                          (le verrou est libéré)
 *
 * Étape 2 (événement payant) : créer la session Stripe Checkout, HORS transaction,
 * pour ne pas garder le verrou pendant un appel réseau qui peut prendre plusieurs secondes.
 *
 * @implements ProcessorInterface<Registration, Registration>
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly PaymentGateway $paymentGateway,
        private readonly TicketRequester $ticketRequester,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        $registration = $this->reservePlace($data, $user);

        if (RegistrationStatus::PendingPayment === $registration->getStatus()) {
            $this->startPayment($registration);
        } else {
            // Gratuit : confirmé tout de suite. Le billet part en asynchrone (RabbitMQ -> worker),
            // APRÈS le commit : le worker doit trouver l'inscription en base.
            $this->ticketRequester->request($registration);
        }

        return $registration;
    }

    private function reservePlace(Registration $registration, User $user): Registration
    {
        $conn = $this->em->getConnection();
        $conn->beginTransaction();

        try {
            $event = $this->em->find(Event::class, $registration->getEvent()->getId(), LockMode::PESSIMISTIC_WRITE);
            $repository = $this->em->getRepository(Registration::class);

            if ($event->getStartsAt() < new \DateTimeImmutable()) {
                throw new UnprocessableEntityHttpException('Cet événement est déjà passé.');
            }
            if ($repository->count(['participant' => $user, 'event' => $event]) > 0) {
                throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
            }
            // Les inscriptions en attente de paiement comptent dans la jauge : la place est réservée
            if ($repository->count(['event' => $event]) >= $event->getCapacity()) {
                throw new ConflictHttpException('Événement complet.');
            }

            $registration
                ->setParticipant($user)
                ->setCreatedAt(new \DateTimeImmutable())
                ->setStatus($event->isFree() ? RegistrationStatus::Confirmed : RegistrationStatus::PendingPayment);

            $this->em->persist($registration);
            $this->em->flush();
            $conn->commit();

            return $registration;
        } catch (UniqueConstraintViolationException) {
            // Filet de sécurité : la base refuse le doublon (participant, event)
            $this->rollBack();
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    private function startPayment(Registration $registration): void
    {
        try {
            $checkout = $this->paymentGateway->createCheckout($registration);
        } catch (PaymentUnavailableException $e) {
            // Stripe injoignable : on annule la réservation pour ne pas bloquer une place
            // qu'aucune session de paiement ne pourra jamais libérer. L'utilisateur réessaie plus tard.
            $this->em->remove($registration);
            $this->em->flush();

            throw new ServiceUnavailableHttpException(60, $e->getMessage(), $e);
        }

        $registration->attachCheckout($checkout->id, $checkout->url);
        $this->em->flush();
    }

    private function rollBack(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
    }
}
