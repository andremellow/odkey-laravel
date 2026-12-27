<?php

use Illuminate\Support\Facades\Route;
use Odkey\Laravel\Http\Controllers\OdkeyController;

Route::get('devices', [OdkeyController::class, 'devices'])->name('devices');
Route::get('person', [OdkeyController::class, 'person'])->middleware('throttle:120,1')->name('person');
Route::post('links', [OdkeyController::class, 'startLink'])->middleware('throttle:10,1')->name('links.start');
Route::get('links/{code}', [OdkeyController::class, 'link'])->middleware('throttle:120,1')->name('links.show');
Route::delete('devices/{device}', [OdkeyController::class, 'unlink'])->whereNumber('device')->name('devices.destroy');
Route::get('approvals/{id}', [OdkeyController::class, 'approval'])->middleware('throttle:120,1')->name('approvals.show');
