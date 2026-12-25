<?php

namespace App\Filament\Resources\WalletDeletionRequests\Pages;

use App\Filament\Resources\WalletDeletionRequests\WalletDeletionRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListWalletDeletionRequests extends ListRecords
{
    protected static string $resource = WalletDeletionRequestResource::class;
}
