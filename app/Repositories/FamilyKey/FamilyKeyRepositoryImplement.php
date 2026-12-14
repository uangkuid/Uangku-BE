<?php

namespace App\Repositories\FamilyKey;

use App\Models\FamilyKey;
use LaravelEasyRepository\Implementations\Eloquent;

class FamilyKeyRepositoryImplement extends Eloquent implements FamilyKeyRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected FamilyKey $model;

    public function __construct(FamilyKey $model)
    {
        $this->model = $model;
    }

    /**
     * Get a family key by family ID
     */
    public function getFamilyKey(string $familyId): ?FamilyKey
    {
        return $this->model
            ->where('family', $familyId)
            ->first();
    }

    public function markRotationRequired(string $familyId): void
    {
        // The first departure since the last rotation sets the time; later ones keep it.
        $this->model
            ->where('family', $familyId)
            ->whereNull('rotation_required_at')
            ->update(['rotation_required_at' => now()]);
    }
}
