<?php

namespace App\Enum;

enum RegistrationStatus: string
{
    case Confirmed = 'confirmed';
    case PendingPayment = 'pending_payment'; // ticket 2
    case Paid = 'paid'; // ticket 2
}
