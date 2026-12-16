<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stock ledger audit (VLD vs sellable lots)
    |--------------------------------------------------------------------------
    |
    | When enabled, stock mutators record rows in stock_ledger_audit_events whenever
    | screen stock (variation_location_details.qty_available) and sellable purchase-lot
    | remaining diverge or change, or when mapPurchaseSell throws a mismatch.
    |
    */
    'ledger_audit_enabled' => (bool) env('STOCK_LEDGER_AUDIT_ENABLED', false),

    /*
    | When true (default), stock-mutating transactions may call StockLedgerGuard::assertBalanced
    | before commit so VLD cannot drift from clamped sellable lots.
    */
    'ledger_guard_enabled' => filter_var(env('STOCK_LEDGER_GUARD_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

];
