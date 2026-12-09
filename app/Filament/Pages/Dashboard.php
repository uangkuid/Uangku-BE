<?php

namespace App\Filament\Pages;

use BackedEnum;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected static string|BackedEnum|null $navigationIcon = 'fluentui-home-24-o';

    protected static string|BackedEnum|null $activeNavigationIcon = 'fluentui-home-24';

    public function getColumns(): int|array
    {
        return 3;
    }
}
