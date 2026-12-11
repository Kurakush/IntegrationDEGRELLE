<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Twig\Environment;

/**
 * Billet PDF : template Twig -> HTML -> PDF (dompdf), avec un QR code contenant l'UUID du billet.
 * Utilisé par le worker (envoi par mail) et par le téléchargement depuis le front.
 */
final class TicketPdfGenerator
{
    public function __construct(private readonly Environment $twig)
    {
    }

    /** @return string le contenu binaire du PDF */
    public function generate(Ticket $ticket): string
    {
        // QR code en SVG : pas besoin de l'extension GD (absente de l'image Docker de l'API)
        $qrCode = (new SvgWriter())->write(new QrCode(data: $ticket->getId()->toRfc4122(), size: 300, margin: 10));
        $html = $this->twig->render('ticket/ticket.html.twig', [
            'ticket' => $ticket,
            'registration' => $ticket->getRegistration(),
            'event' => $ticket->getRegistration()->getEvent(),
            'qrCode' => $qrCode->getDataUri(), // data:image/svg+xml;base64,... (dompdf n'accepte pas le <svg> en ligne)
        ]);

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans'); // police livrée avec dompdf, gère les accents

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
