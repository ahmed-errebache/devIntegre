<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Enum\RegistrationStatus;
use App\Repository\RegistrationRepository;
use App\State\RegistrationProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Inscription d'un utilisateur à un événement.
 * - Post : passe par RegistrationProcessor (transaction + verrou sur l'événement).
 * - GetCollection : filtrée sur l'utilisateur connecté (CurrentUserRegistrationsExtension).
 * - Get / Delete : uniquement le propriétaire de l'inscription.
 */
#[ORM\Entity(repositoryClass: RegistrationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_participant_event', columns: ['participant_id', 'event_id'])]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('ROLE_USER') and object.getParticipant() == user"),
        new Post(security: "is_granted('ROLE_USER')", processor: RegistrationProcessor::class),
        new Delete(security: "is_granted('ROLE_USER') and object.getParticipant() == user"),
    ],
    normalizationContext: ['groups' => ['registration:read']],
    denormalizationContext: ['groups' => ['registration:write']],
    order: ['createdAt' => 'DESC'],
)]
class Registration
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?int $id = null;

    /** Rempli par le processor avec l'utilisateur connecté, jamais par le client. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $participant = null;

    #[ORM\ManyToOne(inversedBy: 'registrations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['registration:read', 'registration:write'])]
    private ?Event $event = null;

    #[ORM\Column]
    #[Groups(['registration:read'])]
    private ?\DateTimeImmutable $createdAt = null;

    /** Identifiant de la session Stripe Checkout (événements payants uniquement). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $checkoutSessionId = null;

    /** Page de paiement Stripe : le front y redirige l'utilisateur, ou lui propose « Payer » plus tard. */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['registration:read'])]
    private ?string $checkoutUrl = null;

    /** Côté inverse : la colonne est dans la table ticket. */
    #[ORM\OneToOne(mappedBy: 'registration')]
    private ?Ticket $ticket = null;

    #[ORM\Column(length: 30, enumType: RegistrationStatus::class)]
    #[Groups(['registration:read'])]
    private RegistrationStatus $status = RegistrationStatus::Confirmed;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getParticipant(): ?User
    {
        return $this->participant;
    }

    public function setParticipant(?User $participant): static
    {
        $this->participant = $participant;

        return $this;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function setStatus(RegistrationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCheckoutSessionId(): ?string
    {
        return $this->checkoutSessionId;
    }

    public function getCheckoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function attachCheckout(string $sessionId, string $url): static
    {
        $this->checkoutSessionId = $sessionId;
        $this->checkoutUrl = $url;

        return $this;
    }

    public function getTicket(): ?Ticket
    {
        return $this->ticket;
    }

    /** Exposé dans l'API (« ticketReady ») : le front affiche « Mon billet ». */
    #[Groups(['registration:read'])]
    public function isTicketReady(): bool
    {
        return null !== $this->ticket;
    }

    /** Inscription définitive (gratuite, ou payée) : elle donne droit à un billet. */
    public function isConfirmed(): bool
    {
        return \in_array($this->status, [RegistrationStatus::Confirmed, RegistrationStatus::Paid], true);
    }
}
