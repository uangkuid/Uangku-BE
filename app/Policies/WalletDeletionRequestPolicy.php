<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\WalletDeletionRequest;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** Deciding a request is not here: it needs `Delete:Wallet` (WalletPolicy::delete). */
class WalletDeletionRequestPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:WalletDeletionRequest');
    }

    public function view(AuthUser $authUser, WalletDeletionRequest $walletDeletionRequest): bool
    {
        return $authUser->can('View:WalletDeletionRequest');
    }
}
