<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One signed-in device. Every refresh replaces the row (new refresh token), while `session_id`,
 * which the tokens carry as `sid`, stays the same until the device signs out. A row with
 * `revoked_at` set is a session the user or an admin signed out; it is kept until its refresh
 * token expires, so that the device presenting it is not taken for a thief.
 */
class UserSeasons extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'refresh_token_hash',
        'previous_refresh_token_hash',
        'rotated_at',
        'users',
        'session_id',
        'device_name',
        'device_type',
        'signed_in_at',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];

    protected $casts = [
        'rotated_at' => 'datetime',
        'signed_in_at' => 'datetime',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];
}
