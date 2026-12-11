<?php

use App\Http\Controllers\Push\PushShownReceiptController;
use Illuminate\Support\Facades\Route;

/*
 * What a service worker tells the site about a push (docs/architecture/
 * push.md, "Receipts"). Outside the web middleware on purpose: whatever
 * cookie the worker sends goes unread, and a push being shown must start no
 * session and count as no visit. Signed with the push's own address and limited per address
 * (AppServiceProvider), it needs no CSRF token.
 */

Route::post('/push/receipts/{delivery}/shown', PushShownReceiptController::class)
    ->whereNumber('delivery')
    ->middleware(['signed:relative', 'throttle:push-receipt'])
    ->name('push.receipts.shown');
