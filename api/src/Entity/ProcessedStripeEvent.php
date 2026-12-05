<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Mémoire des événements Stripe déjà traités : rend le webhook idempotent.
 * L'identifiant Stripe (evt_...) est la clé primaire, donc la base refuse
 * de l'enregistrer deux fois, même si deux livraisons arrivent en même temps.
 */
#[ORM\Entity]
class ProcessedStripeEvent
{
    #[ORM\Column]
    private \DateTimeImmutable $processedAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private string $id,
        #[ORM\Column(length: 100)]
        private string $type,
    ) {
        $this->processedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
