<?php

use Illuminate\Support\Facades\Route;
use Modules\TransactionHistory\Http\Controllers\HistoryController;
use Modules\TransactionHistory\Http\Controllers\InstallController;

Route::middleware(['web', 'setData', 'auth', 'SetSessionData', 'language', 'timezone', 'AdminSidebarMenu', 'CheckUserLogin'])
    ->prefix('transaction-history')
    ->group(function () {
        Route::get('install', [InstallController::class, 'index']);
        Route::get('install/update', [InstallController::class, 'update']);
        Route::get('install/uninstall', [InstallController::class, 'uninstall']);
        Route::get('{id}', [HistoryController::class, 'show'])->whereNumber('id');
    });
