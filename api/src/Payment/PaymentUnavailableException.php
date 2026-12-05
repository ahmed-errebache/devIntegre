<?php

namespace App\Payment;

/**
 * Le paiement est impossible pour l'instant (réseau coupé, mauvaise clé, Stripe en panne...).
 * Exception à nous : le code métier ne dépend pas des exceptions de Stripe.
 */
final class PaymentUnavailableException extends \RuntimeException
{
}
