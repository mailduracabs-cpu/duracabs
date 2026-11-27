<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffBookingCreation extends Model
{
    public $timestamps = false;

    public function staff(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

}
