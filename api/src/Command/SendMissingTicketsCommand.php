<?php

namespace App\Command;

use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Ticket\TicketRequester;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rattrapage : redemande le billet des inscriptions confirmées qui n'en ont pas reçu
 * (typiquement : RabbitMQ était en panne au moment de l'inscription ou du paiement).
 * Sans danger si un billet est déjà en route : le handler est idempotent.
 * Lancée toutes les 5 minutes par le service « scheduler » (compose.yaml).
 */
#[AsCommand(name: 'app:tickets:send-missing', description: 'Redemande les billets jamais envoyés')]
final class SendMissingTicketsCommand
{
    /** On laisse au circuit normal le temps de faire son travail avant de rattraper. */
    private const GRACE_MINUTES = 2;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TicketRequester $ticketRequester,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        /** @var list<Registration> $registrations */
        $registrations = $this->em->createQueryBuilder()
            ->select('r')
            ->from(Registration::class, 'r')
            ->leftJoin('r.ticket', 't')
            ->where('r.status IN (:statuses)')
            ->andWhere('t.id IS NULL OR t.sentAt IS NULL')
            ->andWhere('r.createdAt < :limit')
            ->setParameter('statuses', [RegistrationStatus::Confirmed->value, RegistrationStatus::Paid->value])
            ->setParameter('limit', new \DateTimeImmutable(\sprintf('-%d minutes', self::GRACE_MINUTES)))
            ->getQuery()
            ->getResult();

        $failed = 0;
        foreach ($registrations as $registration) {
            if (!$this->ticketRequester->request($registration)) {
                ++$failed;
            }
        }

        $output->writeln(\sprintf('%d billet(s) redemandé(s), %d échec(s).', \count($registrations) - $failed, $failed));

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
