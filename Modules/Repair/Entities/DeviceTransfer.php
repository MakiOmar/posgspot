<?php

namespace Modules\Repair\Entities;

use Illuminate\Database\Eloquent\Model;

class DeviceTransfer extends Model
{
    public const STATUS_IN_TRANSIT = 'in_transit';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_INTERNAL = 'internal';

    public const TYPE_EXTERNAL = 'external';

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'repair_device_transfers';

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'sent_at' => 'datetime',
        'received_at' => 'datetime',
    ];

    public function jobSheet()
    {
        return $this->belongsTo(JobSheet::class, 'job_sheet_id');
    }

    public function fromLocation()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'from_location_id');
    }

    public function fromExternalLocation()
    {
        return $this->belongsTo(ExternalLocation::class, 'from_external_location_id');
    }

    public function toLocation()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'to_location_id');
    }

    public function toExternalLocation()
    {
        return $this->belongsTo(ExternalLocation::class, 'to_external_location_id');
    }

    public function sentBy()
    {
        return $this->belongsTo(\App\User::class, 'sent_by');
    }

    public function receivedBy()
    {
        return $this->belongsTo(\App\User::class, 'received_by');
    }

    public function scopeInTransit($query)
    {
        return $query->where('status', self::STATUS_IN_TRANSIT);
    }

    public function isInTransit(): bool
    {
        return $this->status === self::STATUS_IN_TRANSIT;
    }

    /**
     * Internal receive: admin/superadmin, or a user permitted at the destination branch.
     * External receive: admin/superadmin, or the user who started the transfer.
     */
    public function userCanConfirmReceive(\App\User $user, bool $privileged = false): bool
    {
        if ($privileged || $user->can('superadmin')) {
            return true;
        }

        if ($this->to_type === self::TYPE_EXTERNAL) {
            return ! empty($this->sent_by) && (int) $this->sent_by === (int) $user->id;
        }

        if ($this->to_type !== self::TYPE_INTERNAL || empty($this->to_location_id)) {
            return false;
        }

        $permitted = $user->permitted_locations($user->business_id);
        if ($permitted === 'all') {
            return true;
        }

        return in_array((int) $this->to_location_id, array_map('intval', (array) $permitted), true);
    }

    public function fromPlaceName(): string
    {
        if ($this->from_type === self::TYPE_EXTERNAL) {
            return $this->fromExternalLocation->name ?? __('repair::lang.external_location');
        }

        return $this->fromLocation->name ?? __('business.location');
    }

    public function toPlaceName(): string
    {
        if ($this->to_type === self::TYPE_EXTERNAL) {
            return $this->toExternalLocation->name ?? __('repair::lang.external_location');
        }

        return $this->toLocation->name ?? __('business.location');
    }

    public function statusDisplay(): string
    {
        return match ($this->status) {
            self::STATUS_IN_TRANSIT => __('repair::lang.transfer_in_transit'),
            self::STATUS_RECEIVED => __('repair::lang.transfer_received'),
            self::STATUS_CANCELLED => __('repair::lang.transfer_cancelled'),
            default => $this->status,
        };
    }
}
