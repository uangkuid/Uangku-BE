<?php

namespace App\Http\Resources\Models;

use App\Repositories\S3\S3Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $subCategory = null;

        if ($this->sub_category_id) {
            $subCategory = [
                'id' => $this->sub_category_id,
                'name' => $this->sub_category_name,
            ];
        }

        $icon = null;

        if (! empty($this->category_icon)) {
            $icon = app(S3Repository::class)->getData('category', $this->category_icon);
        }

        $transfer = null;

        if ($this->transfer_id) {
            $transfer = [
                'id' => $this->transfer_id,
                'direction' => $this->transfer_direction,
                'counterpart' => $this->counterpart_wallet_id === null ? null : [
                    'transaction_id' => $this->counterpart_transaction_id,
                    'wallet_id' => $this->counterpart_wallet_id,
                ],
            ];
        }

        return [
            'id' => $this->id,
            'users' => $this->users,
            'recorded_by' => $this->recorded_by,
            'categories' => [
                'id' => $this->categories,
                'name' => $this->category_name,
                'icon' => $icon,
            ],
            'transaction_type' => [
                'id' => $this->transaction_type_id,
                'name' => $this->transaction_type_name,
            ],
            'amount' => $this->amount,
            'transaction_date' => $this->transaction_date,
            'revision' => $this->revision,
            'note' => $this->note,
            'sub_categories' => $subCategory,
            'transfer' => $transfer,
            'wallet' => [
                'id' => $this->wallet_id,
                'name' => $this->wallet_name,
                'family_id' => $this->wallet_family_id,
                'key_version' => $this->wallet_key_version,
            ],
            'created_at' => optional($this->created_at)->timezone('Asia/Jakarta')->toIso8601String(),
            'updated_at' => optional($this->updated_at)->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
