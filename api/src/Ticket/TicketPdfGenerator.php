<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Dompdf\Dompdf;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Twig\Environment;

/**
 * Billet PDF : template Twig -> HTML -> PDF (dompdf), avec un QR code contenant le code du billet.
 */
final class TicketPdfGenerator
{
    public function __construct(private readonly Environment $twig)
    {
    }

    /** @return string le contenu binaire du PDF */
    public function generate(Ticket $ticket): string
    {
        $registration = $ticket->getRegistration();

        $qrCode = (new PngWriter())->write(new QrCode($ticket->getCode()->toRfc4122()));

        $html = $this->twig->render('ticket/ticket.html.twig', [
            'ticket' => $ticket,
            'event' => $registration->getEvent(),
            'email' => $registration->getParticipant()->getEmail(),
            'qrCode' => $qrCode->getDataUri(), // image intégrée dans le HTML, pas de fichier à gérer
        ]);

        $dompdf = new Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A5');
        $dompdf->render();

        return $dompdf->output();
    }
}
