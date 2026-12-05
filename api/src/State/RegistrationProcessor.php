<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Enum\RegistrationStatus;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Inscription à un événement, sûre face aux requêtes simultanées.
 *
 * 1. BEGIN
 * 2. SELECT ... FROM event WHERE id = ? FOR UPDATE   (les autres requêtes attendent ici)
 * 3. SELECT COUNT(*) FROM registration WHERE event_id = ?
 * 4. INSERT INTO registration ...
 * 5. COMMIT                                          (le verrou est libéré)
 *
 * @implements ProcessorInterface<Registration, Registration>
 */
final class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Registration
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        $conn = $this->em->getConnection();
        $conn->beginTransaction();

        try {
            $event = $this->em->find(Event::class, $data->getEvent()->getId(), LockMode::PESSIMISTIC_WRITE);
            $repository = $this->em->getRepository(Registration::class);

            if ($event->getStartsAt() < new \DateTimeImmutable()) {
                throw new UnprocessableEntityHttpException('Cet événement est déjà passé.');
            }
            if ($repository->count(['participant' => $user, 'event' => $event]) > 0) {
                throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
            }
            if ($repository->count(['event' => $event]) >= $event->getCapacity()) {
                throw new ConflictHttpException('Événement complet.');
            }

            $data
                ->setParticipant($user)
                ->setCreatedAt(new \DateTimeImmutable())
                ->setStatus(RegistrationStatus::Confirmed);

            $this->em->persist($data);
            $this->em->flush();
            $conn->commit();

            return $data;
        } catch (UniqueConstraintViolationException) {
            // Filet de sécurité : la base refuse le doublon (participant, event)
            $this->rollBack();
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    private function rollBack(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
    }
}
