<?php

namespace App\Enums;

/** Which side of a transfer a transaction is: `out` leaves its wallet, `in` arrives in it. */
enum TransferDirection: string
{
    case Out = 'out';
    case In = 'in';
}
