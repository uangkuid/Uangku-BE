<?php

use Illuminate\Support\Facades\Route;

// The landing page lives at orata.id (Uangku-Homepage); this app only serves the API and the panel.
Route::redirect('/', 'https://orata.id');
