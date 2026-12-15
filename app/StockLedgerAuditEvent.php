<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class StockLedgerAuditEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'context' => 'array',
        'vld_before' => 'float',
        'vld_after' => 'float',
        'sellable_before' => 'float',
        'sellable_after' => 'float',
        'gap_before' => 'float',
        'gap_after' => 'float',
        'created_at' => 'datetime',
    ];
}
