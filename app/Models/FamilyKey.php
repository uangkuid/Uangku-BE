<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FamilyKey extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'public_key',
        'key_version',
        'family',
        'rotation_required_at',
    ];

    protected function casts(): array
    {
        return [
            'rotation_required_at' => 'datetime',
        ];
    }
}
