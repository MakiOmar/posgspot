<?php

namespace App\Http\Middleware;

use App\Services\Stock\StockLedgerAuditor;
use Closure;
use Illuminate\Http\Request;

/**
 * Starts a per-request correlation id for stock ledger audit events when enabled.
 */
class StockLedgerAuditContext
{
    public function __construct(private StockLedgerAuditor $auditor)
    {
    }

    /**
     * @param  \Closure(\Illuminate\Http\Request): mixed  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if ($this->auditor->enabled()) {
            $this->auditor->beginRequestContext($request);
        }

        return $next($request);
    }
}