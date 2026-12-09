<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * One envelope re-sealed to a rotation's candidate key, waiting for the commit.
 */
class FamilyKeyRotationRecord extends BaseModel
{
    use HasUuids;

    protected $fillable = [
        'rotation',
        'record_table',
        'record_id',
        'field',
        'revision',
        'envelope',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
        ];
    }
}
