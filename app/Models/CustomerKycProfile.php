<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CustomerKycProfile extends Model
{
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['session_ref', 'session_url', 'evidence'];

    protected $casts = [
        'session_ref' => 'encrypted',
        'session_url' => 'encrypted',
        'evidence' => 'encrypted:array',
        'consented_at' => 'datetime',
        'verified_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function locked(): bool
    {
        return in_array($this->state, ['pending_review', 'verified'], true);
    }
}
