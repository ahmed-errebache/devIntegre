<?php

namespace App\Payment;

use App\Entity\Registration;

/**
 * Notre contrat de paiement. Le reste de l'application ne connaît que cette interface,
 * jamais Stripe directement : on peut changer de prestataire ou simuler le paiement
 * dans les tests sans toucher au code métier.
 */
interface PaymentGateway
{
    /**
     * Crée une session de paiement pour une inscription en attente.
     *
     * @throws PaymentUnavailableException si le prestataire est injoignable ou refuse la demande
     */
    public function createCheckout(Registration $registration): CheckoutSession;
}
