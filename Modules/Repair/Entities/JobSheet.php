<?php

namespace Modules\Repair\Entities;

use App\Variation;
use Illuminate\Database\Eloquent\Model;

class JobSheet extends Model
{
    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'checklist' => 'array',
        'parts' => 'array',
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'repair_job_sheets';

    /**
     * Return the customer for the project.
     */
    public function customer()
    {
        return $this->belongsTo(\App\Contact::class, 'contact_id');
    }

    /**
     * user added job sheet.
     */
    public function createdBy()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    /**
     * technecian for job sheet.
     */
    public function technician()
    {
        return $this->belongsTo(\App\User::class, 'service_staff');
    }

    /**
     * status of job sheet.
     */
    public function status()
    {
        return $this->belongsTo('Modules\Repair\Entities\RepairStatus', 'status_id');
    }

    /**
     * get device for job sheet
     */
    public function Device()
    {
        return $this->belongsTo(\App\Category::class, 'device_id');
    }

    /**
     * get Brand for job sheet
     */
    public function Brand()
    {
        return $this->belongsTo(\App\Brands::class, 'brand_id');
    }

    /**
     * get device model for job sheet
     */
    public function deviceModel()
    {
        return $this->belongsTo('Modules\Repair\Entities\DeviceModel', 'device_model_id');
    }

    /**
     * get business location for job sheet
     */
    public function businessLocation()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'location_id');
    }

    /**
     * Location where the device currently is (staff/POS only; may differ from intake).
     */
    public function currentLocation()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'current_location_id');
    }

    /**
     * External place where the device currently is (staff/POS only).
     */
    public function currentExternalLocation()
    {
        return $this->belongsTo(ExternalLocation::class, 'current_external_location_id');
    }

    public function transfers()
    {
        return $this->hasMany(DeviceTransfer::class, 'job_sheet_id');
    }

    public function openTransfer()
    {
        return $this->hasOne(DeviceTransfer::class, 'job_sheet_id')
            ->where('status', DeviceTransfer::STATUS_IN_TRANSIT)
            ->latest('id');
    }

    public function comments()
    {
        return $this->hasMany(JobSheetComment::class, 'job_sheet_id');
    }

    /**
     * Effective current internal location id (falls back to intake location).
     * Null when the device is at an external location.
     */
    public function effectiveCurrentLocationId(): ?int
    {
        if (! empty($this->current_external_location_id)) {
            return null;
        }

        return ! empty($this->current_location_id)
            ? (int) $this->current_location_id
            : (! empty($this->location_id) ? (int) $this->location_id : null);
    }

    /**
     * Current place for staff UI: type internal|external, id, name.
     *
     * @return array{type: string, id: int|null, name: string}
     */
    public function effectiveCurrentPlace(): array
    {
        if (! empty($this->current_external_location_id)) {
            $external = $this->relationLoaded('currentExternalLocation')
                ? $this->currentExternalLocation
                : $this->currentExternalLocation()->first();

            return [
                'type' => DeviceTransfer::TYPE_EXTERNAL,
                'id' => (int) $this->current_external_location_id,
                'name' => $external->name ?? __('repair::lang.external_location'),
            ];
        }

        $internalId = $this->effectiveCurrentLocationId();
        if (! empty($internalId)) {
            if (! empty($this->current_location_id) && $this->relationLoaded('currentLocation') && $this->currentLocation) {
                $name = $this->currentLocation->name;
            } elseif ($this->relationLoaded('businessLocation') && $this->businessLocation && (int) $this->location_id === (int) $internalId) {
                $name = $this->businessLocation->name;
            } else {
                $location = \App\BusinessLocation::find($internalId);
                $name = $location->name ?? __('business.location');
            }

            return [
                'type' => DeviceTransfer::TYPE_INTERNAL,
                'id' => (int) $internalId,
                'name' => $name,
            ];
        }

        return [
            'type' => DeviceTransfer::TYPE_INTERNAL,
            'id' => null,
            'name' => '-',
        ];
    }

    /**
     * Apply a confirmed destination as the device's current place.
     */
    public function applyCurrentPlace(string $type, ?int $location_id, ?int $external_location_id): void
    {
        if ($type === DeviceTransfer::TYPE_EXTERNAL) {
            $this->current_external_location_id = $external_location_id;
            $this->current_location_id = null;
        } else {
            $this->current_location_id = $location_id;
            $this->current_external_location_id = null;
        }
    }

    /**
     * Get the repair for the job sheet
     */
    public function invoices()
    {
        return $this->hasMany(\App\Transaction::class, 'repair_job_sheet_id');
    }

    public function media()
    {
        return $this->morphMany(\App\Media::class, 'model');
    }

    public function getPartsUsed()
    {
        $parts = [];
        if (! empty($this->parts)) {
            $variation_ids = [];
            $job_sheet_parts = $this->parts;

            foreach ($job_sheet_parts as $key => $value) {
                $variation_ids[] = $key;
            }

            $variations = Variation::whereIn('id', $variation_ids)
                                ->with(['product_variation', 'product', 'product.unit'])
                                ->get();

            foreach ($variations as $variation) {
                $parts[$variation->id]['variation_id'] = $variation->id;
                $parts[$variation->id]['variation_name'] = $variation->full_name;
                $parts[$variation->id]['unit'] = $variation->product->unit->short_name;
                $parts[$variation->id]['unit_id'] = $variation->product->unit->id;
                $parts[$variation->id]['quantity'] = $job_sheet_parts[$variation->id]['quantity'];
            }
        }

        return $parts;
    }
}
