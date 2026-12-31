<?php

namespace App\Modules\Orders\Enums;

enum PaymentTransactionType: string
{
    case Payment = 'payment';
    case Refund = 'refund';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';
}
