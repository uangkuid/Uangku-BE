<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionType extends Model
{
    use HasFactory, HasUuids;

    /** The type of both sides of a transfer; a migration adds it. */
    public const TRANSFER_ID = '3f0c1a52-6d1e-4b57-9a43-7c2e5d8b1f60';

    protected $fillable = [
        'name',
    ];

    public function categories()
    {
        return $this->hasMany(Category::class, 'transaction_types'); // 'transaction_types' adalah foreign key di tabel 'Categories'
    }
}
