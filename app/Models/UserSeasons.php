<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserSeasons extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'refresh_token_hash',
        'previous_refresh_token_hash',
        'rotated_at',
        'users',
    ];

    protected $casts = [
        'rotated_at' => 'datetime',
    ];
}
