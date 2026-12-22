<?php

// Add these to routes/web.php or routes/api.php (adjust the URLs in the test if
// you use the /api prefix). No auth here, to keep the example small.

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::post('/orders/{order}/pay', [OrderController::class, 'pay']);
Route::post('/orders/{order}/ship', [OrderController::class, 'ship']);
Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);
