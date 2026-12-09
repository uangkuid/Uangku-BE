<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A family key rotation in progress (docs/encryption.md §9). Expired rows count as aborted.
 */
class FamilyKeyRotation extends BaseModel
{
    use HasUuids;

    protected $fillable = [
        'family',
        'started_by',
        'key_version',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'key_version' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(FamilyKeyRotationRecord::class, 'rotation');
    }
}
