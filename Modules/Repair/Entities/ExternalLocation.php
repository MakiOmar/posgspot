<?php

namespace Modules\Repair\Entities;

use Illuminate\Database\Eloquent\Model;

class ExternalLocation extends Model
{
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
    protected $table = 'repair_external_locations';

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function createdBy()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', 1);
    }

    public function scopeForBusiness($query, int $business_id)
    {
        return $query->where('business_id', $business_id);
    }

    /**
     * Dropdown of active external locations for a business.
     *
     * @return \Illuminate\Support\Collection
     */
    public static function forDropdown(int $business_id, bool $active_only = true)
    {
        $query = static::forBusiness($business_id)->orderBy('name');

        if ($active_only) {
            $query->active();
        }

        return $query->pluck('name', 'id');
    }

    public function getDisplayLabelAttribute(): string
    {
        $parts = array_filter([
            $this->name,
            $this->city,
            $this->contact_name,
        ]);

        return implode(' — ', $parts);
    }
}
