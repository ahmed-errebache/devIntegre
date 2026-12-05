<?php

namespace App\Command;

use App\Entity\Registration;
use App\Enum\RegistrationStatus;
use App\Payment\StripePaymentGateway;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Filet de sécurité des paiements abandonnés.
 *
 * Normalement Stripe envoie checkout.session.expired au bout de 31 minutes et le webhook libère la place.
 * Mais si ce webhook n'arrive jamais (API arrêtée à ce moment-là, Stripe CLI coupée...), la place
 * resterait bloquée pour toujours. Cette commande supprime les inscriptions encore « en attente de
 * paiement » après 35 minutes : la session Stripe a expiré, plus personne ne peut payer.
 *
 * Lancée toutes les 5 minutes par le service « scheduler » (compose.yaml).
 */
#[AsCommand(name: 'app:registrations:expire', description: 'Libère les places des paiements abandonnés')]
final class ExpireRegistrationsCommand
{
    /** Durée de vie de la session Stripe + une marge de sécurité. */
    public const DELAY_MINUTES = StripePaymentGateway::SESSION_TTL_MINUTES + 4;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $limit = new \DateTimeImmutable(\sprintf('-%d minutes', self::DELAY_MINUTES));

        $count = $this->em->createQueryBuilder()
            ->delete(Registration::class, 'r')
            ->where('r.status = :pending')
            ->andWhere('r.createdAt < :limit')
            ->setParameter('pending', RegistrationStatus::PendingPayment->value)
            ->setParameter('limit', $limit)
            ->getQuery()
            ->execute();

        $output->writeln(\sprintf('%d inscription(s) en attente expirée(s), place(s) libérée(s).', $count));

        return Command::SUCCESS;
    }
}
