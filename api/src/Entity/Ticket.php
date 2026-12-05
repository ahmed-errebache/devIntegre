<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Billet d'une inscription confirmée (gratuite ou payée).
 *
 * - code : UUID v4 aléatoire (122 bits), impossible à deviner. C'est lui qui est dans le QR code.
 * - registration : OneToOne, donc colonne UNIQUE en base : jamais deux billets pour une inscription,
 *   même si le message est traité deux fois en parallèle.
 */
#[ORM\Entity]
class Ticket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $code;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Rempli quand le mail est parti : un retraitement du message ne renvoie pas le billet. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\OneToOne(inversedBy: 'ticket')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Registration $registration,
    ) {
        $this->code = Uuid::v4();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): Uuid
    {
        return $this->code;
    }

    public function getRegistration(): Registration
    {
        return $this->registration;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function markAsSent(): static
    {
        $this->sentAt = new \DateTimeImmutable();

        return $this;
    }
}
