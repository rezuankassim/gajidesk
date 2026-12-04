<?php

namespace App\Enums;

enum PayBasis: string
{
    case Monthly = 'monthly';
    case Daily = 'daily';
    case Hourly = 'hourly';
}
