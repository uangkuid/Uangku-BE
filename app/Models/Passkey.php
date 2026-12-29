<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Passkey extends BaseModel
{
    use HasUuids;

    public const NAME_MAX_LENGTH = 40;

    protected $fillable = [
        'users',
        'name',
        'credential_id',
        'credential_id_hash',
        'credential',
        'wrapped_private_key',
        'wrapped_sign_private_key',
        'last_used_at',
    ];

    protected $hidden = [
        'credential_id_hash',
        'credential',
        'wrapped_private_key',
        'wrapped_sign_private_key',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];
}
