<?php

namespace Modules\Repair\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobSheetComment extends Model
{
    use SoftDeletes;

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
    protected $table = 'repair_job_sheet_comments';

    public function jobSheet()
    {
        return $this->belongsTo(JobSheet::class, 'job_sheet_id');
    }

    public function author()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    /**
     * Only the comment author or an admin may delete it.
     */
    public function canBeDeletedBy($actor): bool
    {
        if (! $actor) {
            return false;
        }

        if ((int) $this->created_by === (int) $actor->id) {
            return true;
        }

        if (method_exists($actor, 'can') && $actor->can('superadmin')) {
            return true;
        }

        return method_exists($actor, 'hasRole')
            && $actor->hasRole('Admin#'.$actor->business_id);
    }
}
