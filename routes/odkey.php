<?php

use Illuminate\Support\Facades\Route;
use Odkey\Laravel\Http\Controllers\OdkeyController;

// The last part of each limit names its own counter. Without it Laravel keeps one for each person, shared by all of
// these and by the app's own routes, and the page's checks would use up the limit for making a QR.
Route::get('devices', [OdkeyController::class, 'devices'])->name('devices');
Route::get('person', [OdkeyController::class, 'person'])->middleware('throttle:120,1,odkey.person')->name('person');
Route::post('links', [OdkeyController::class, 'startLink'])->middleware('throttle:10,1,odkey.links.start')->name('links.start');
Route::get('links/{code}', [OdkeyController::class, 'link'])->middleware('throttle:120,1,odkey.links.show')->name('links.show');
Route::delete('devices/{device}', [OdkeyController::class, 'unlink'])->whereNumber('device')->name('devices.destroy');
Route::get('approvals/{id}', [OdkeyController::class, 'approval'])->middleware('throttle:120,1,odkey.approvals.show')->name('approvals.show');
