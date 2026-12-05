<?php

namespace App\Payment;

/**
 * Ce que le prestataire renvoie : un identifiant (pour retrouver la session plus tard)
 * et l'URL de la page de paiement vers laquelle rediriger le navigateur.
 */
final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
