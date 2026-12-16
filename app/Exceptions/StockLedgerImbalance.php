<?php

namespace App\Exceptions;

use Exception;

/**
 * Screen stock (VLD) does not match clamped sellable purchase-lot remaining.
 */
class StockLedgerImbalance extends Exception
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
