<?php

declare(strict_types=1);

namespace App\Domain\Billing;

enum PaymentAttemptStatus: string
{
    case Creating = 'creating';
    case Pending = 'pending';
    case Paid = 'paid';
    case Expired = 'expired';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
