<?php

use App\Http\Controllers\Api\ProductController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Read-only product API
|--------------------------------------------------------------------------
|
| Disabled (404) unless STOCK_API_KEY is set. Callers must send the key in
| the X-Api-Key header (checked for the whole API group in
| bootstrap/app.php, before route-model binding). Rate limited to 60 requests per minute per client.
| There are intentionally no write routes: stock is only changed through
| the admin panel so every change is attributed and audited.
|
*/

Route::middleware(['throttle:60,1'])->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product');
});
