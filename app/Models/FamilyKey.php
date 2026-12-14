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
        'secret_wrapped_private_key',
        'secret_kek',
        'secret_generation',
    ];

    protected function casts(): array
    {
        return [
            'rotation_required_at' => 'datetime',
            'secret_generation' => 'integer',
        ];
    }

    /** Whether the family has a Family Secret Key (docs/encryption.md §9.2). */
    public function hasSecretKey(): bool
    {
        return (int) $this->secret_generation > 0;
    }
}
