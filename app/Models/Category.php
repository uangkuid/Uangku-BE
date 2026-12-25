<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends BaseModel
{
    use HasFactory, HasUuids;

    /** The category of both sides of a transfer; a migration adds it. */
    public const TRANSFER_ID = '8b7d4e19-2c35-4f6a-b1d8-0e9a6c3f5247';

    protected $fillable = [
        'name',
        'transaction_types',
        'icon',
    ];

    protected $defaultSelect = [
        'id',
        'name',
        'icon',
        'transaction_types',
        'created_at',
        'updated_at',
    ];

    public function newQuery(): Builder
    {
        return parent::newQuery()->select($this->defaultSelect);
    }

    public function newQueryWithoutScopes()
    {
        return parent::newQueryWithoutScopes()->select($this->defaultSelect);
    }

    protected static function booted(): void
    {
        // Every transfer is recorded under it.
        static::deleting(fn (Category $category): ?bool => $category->id === self::TRANSFER_ID ? false : null);
    }

    public function transactionTypes(): BelongsTo
    {
        return $this->belongsTo(TransactionType::class, 'transaction_types');
    }

    public function subCategories(): HasMany
    {
        return $this->hasMany(SubCategory::class, 'categories', 'id');
    }
}
