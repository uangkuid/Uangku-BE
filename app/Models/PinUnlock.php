<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PinUnlock extends Model
{
    use HasUuids;

    /** After this the device needs the password again, so the user does not forget it. */
    public const LIFETIME_DAYS = 30;

    protected $fillable = [
        'users',
        'secret',
        'expires_at',
    ];

    protected $hidden = [
        'secret',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
