<?php

use Illuminate\Support\Facades\Route;
use Modules\LinkPayment\Http\Controllers\InstallController;
use Modules\LinkPayment\Http\Controllers\LinkPaymentController;
use Modules\LinkPayment\Http\Controllers\PartyEntryController;

Route::middleware(['web', 'setData', 'auth', 'SetSessionData', 'language', 'timezone', 'AdminSidebarMenu', 'CheckUserLogin'])
    ->prefix('link-payment')
    ->group(function () {
        Route::get('linkable', [LinkPaymentController::class, 'linkable']);
        // party ledger: click a row to see its related transactions
        Route::get('ledger-row', [LinkPaymentController::class, 'ledgerRow']);
        Route::get('return-check', [LinkPaymentController::class, 'returnCheck']);
        // party Payments tab: where the Edit button of a payment should go
        Route::get('payment-edit-target', [LinkPaymentController::class, 'paymentEditTarget']);

        // Payment In: receive one payment from a party and apply it to selected invoices
        Route::get('payment-in', [LinkPaymentController::class, 'paymentIn'])->name('linkpayment.payment_in');
        Route::get('payment-in/contacts', [LinkPaymentController::class, 'paymentInContacts']);
        Route::get('payment-in/invoices', [LinkPaymentController::class, 'paymentInInvoices']);
        Route::post('payment-in', [LinkPaymentController::class, 'storePaymentIn']);
        Route::get('payment-in/list', [LinkPaymentController::class, 'paymentInList'])->name('linkpayment.payment_in_list');
        Route::get('payment-in/{id}/edit', [LinkPaymentController::class, 'paymentInEdit'])->whereNumber('id');
        Route::put('payment-in/{id}', [LinkPaymentController::class, 'updatePaymentIn'])->whereNumber('id');
        Route::get('payment-in/{id}/history', [LinkPaymentController::class, 'paymentInHistory'])->whereNumber('id');

        // Payment Out: make one payment to a party and apply it to selected purchases
        Route::get('payment-out', [LinkPaymentController::class, 'paymentOut'])->name('linkpayment.payment_out');
        Route::get('payment-out/contacts', [LinkPaymentController::class, 'paymentOutContacts']);
        Route::get('payment-out/invoices', [LinkPaymentController::class, 'paymentOutInvoices']);
        Route::post('payment-out', [LinkPaymentController::class, 'storePaymentOut']);
        Route::get('payment-out/list', [LinkPaymentController::class, 'paymentOutList'])->name('linkpayment.payment_out_list');
        Route::get('payment-out/{id}/edit', [LinkPaymentController::class, 'paymentOutEdit'])->whereNumber('id');
        Route::put('payment-out/{id}', [LinkPaymentController::class, 'updatePaymentOut'])->whereNumber('id');
        Route::get('payment-out/{id}/history', [LinkPaymentController::class, 'paymentOutHistory'])->whereNumber('id');

        // Journal Entry / Party to Party (party balance only)
        Route::get('party-entry/contacts', [PartyEntryController::class, 'contacts']);
        Route::get('journal-entry', [PartyEntryController::class, 'journalList'])->name('linkpayment.journal_entry_list');
        Route::get('journal-entry/create', [PartyEntryController::class, 'journalCreate']);
        Route::post('journal-entry', [PartyEntryController::class, 'journalStore']);
        Route::delete('journal-entry/{id}', [PartyEntryController::class, 'journalDestroy'])->whereNumber('id');
        Route::get('journal-entry/{id}/edit', [PartyEntryController::class, 'journalEdit'])->whereNumber('id');
        Route::post('journal-entry/{id}/update', [PartyEntryController::class, 'journalUpdate'])->whereNumber('id');
        Route::get('journal-entry/{id}/history', [PartyEntryController::class, 'journalHistory'])->whereNumber('id');
        Route::get('party-to-party', [PartyEntryController::class, 'transferList'])->name('linkpayment.party_transfer_list');
        Route::get('party-to-party/create', [PartyEntryController::class, 'transferCreate']);
        Route::post('party-to-party', [PartyEntryController::class, 'transferStore']);
        Route::delete('party-to-party/{id}', [PartyEntryController::class, 'transferDestroy'])->whereNumber('id');
        Route::get('party-to-party/{id}/edit', [PartyEntryController::class, 'transferEdit'])->whereNumber('id');
        Route::post('party-to-party/{id}/update', [PartyEntryController::class, 'transferUpdate'])->whereNumber('id');
        Route::get('party-to-party/{id}/history', [PartyEntryController::class, 'transferHistory'])->whereNumber('id');

        Route::get('install', [InstallController::class, 'index']);
        Route::get('install/update', [InstallController::class, 'update']);
        Route::get('install/uninstall', [InstallController::class, 'uninstall']);
    });
