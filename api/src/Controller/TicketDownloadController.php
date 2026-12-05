<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Entity\User;
use App\Ticket\TicketPdfGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /api/registrations/{id}/ticket : retélécharger son billet PDF.
 * Protégé par le JWT (firewall « api ») ; le billet d'un autre renvoie 403.
 */
final class TicketDownloadController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly TicketPdfGenerator $pdfGenerator,
    ) {
    }

    #[Route('/api/registrations/{id}/ticket', name: 'ticket_download', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(int $id): Response
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        $registration = $this->em->find(Registration::class, $id);
        if (null === $registration) {
            throw new NotFoundHttpException('Inscription introuvable.');
        }
        if ($registration->getParticipant() !== $user) {
            throw new AccessDeniedHttpException("Ce billet n'est pas le vôtre.");
        }
        $ticket = $registration->getTicket();
        if (null === $ticket) {
            throw new NotFoundHttpException('Billet pas encore disponible.');
        }

        return new Response($this->pdfGenerator->generate($ticket), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'billet-'.$id.'.pdf'),
        ]);
    }
}
