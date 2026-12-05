<?php

namespace App\Payment;

use App\Entity\Registration;
use Stripe\Exception\ApiErrorException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Implémentation Stripe Checkout de PaymentGateway.
 * Seule classe de l'application qui parle à Stripe pour créer un paiement.
 */
final class StripePaymentGateway implements PaymentGateway
{
    /** Durée de vie de la session Checkout. Stripe impose au moins 30 minutes. */
    public const SESSION_TTL_MINUTES = 31;

    public function __construct(
        private readonly StripeClient $stripe,
        #[Autowire(env: 'FRONT_URL')]
        private readonly string $frontUrl,
    ) {
        // Par défaut le SDK attend jusqu'à 80 s : si Stripe est injoignable,
        // l'utilisateur doit avoir une réponse rapide, pas une page qui tourne.
        CurlClient::instance()->setConnectTimeout(5)->setTimeout(10);
    }

    public function createCheckout(Registration $registration): CheckoutSession
    {
        $event = $registration->getEvent();

        try {
            $session = $this->stripe->checkout->sessions->create([
                'mode' => 'payment',
                'customer_email' => $registration->getParticipant()->getEmail(),
                // Permet au webhook de retrouver l'inscription payée
                'client_reference_id' => (string) $registration->getId(),
                'metadata' => ['registration_id' => (string) $registration->getId()],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $event->getPrice(), // en centimes, comme notre champ price
                        'product_data' => ['name' => $event->getTitle()],
                    ],
                ]],
                // Retour du navigateur : purement informatif, la vraie confirmation vient du webhook
                'success_url' => $this->frontUrl.'/events?payment=success',
                'cancel_url' => $this->frontUrl.'/events?payment=cancel',
                // Passé ce délai, Stripe envoie checkout.session.expired : on libérera la place
                'expires_at' => time() + self::SESSION_TTL_MINUTES * 60,
            ]);
        } catch (ApiErrorException $e) {
            throw new PaymentUnavailableException('Le paiement est momentanément indisponible. Réessayez dans quelques minutes.', previous: $e);
        }

        return new CheckoutSession($session->id, $session->url);
    }
}
