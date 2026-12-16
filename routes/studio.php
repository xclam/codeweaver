<?php

use Illuminate\Support\Facades\Route;
use WildFoundry\CodeWeaver\Http\Controllers\Auth\LoginController;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityEditor;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityList;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\AccountProfile;

// -------------------------------------------------------------------------
// Authentication (no auth middleware — public)
// -------------------------------------------------------------------------

Route::middleware('web')->group(function () {
    Route::get('/studio/login', [LoginController::class, 'showLoginForm'])
        ->name('codeweaver.login');

    Route::post('/studio/login', [LoginController::class, 'login'])
        ->name('codeweaver.login.post');

    Route::post('/studio/logout', [LoginController::class, 'logout'])
        ->name('codeweaver.logout');
});

// -------------------------------------------------------------------------
// Studio (requires authentication)
// -------------------------------------------------------------------------

Route::middleware(['web', 'auth'])
    ->prefix('studio')
    ->name('codeweaver.studio.')
    ->group(function () {

        // Dashboard
        Route::get('/', fn() => view('codeweaver::livewire.studio.dashboard'))
            ->name('dashboard');

        // Development — Entity management
        Route::prefix('development')->name('entities.')->group(function () {
            Route::get('/entities',              EntityList::class)->name('index');
            Route::get('/entities/create',       EntityEditor::class)->name('create');
            Route::get('/entities/{id}/edit',    EntityEditor::class)->name('edit');
        });

        // Settings
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/account', AccountProfile::class)->name('account');
        });
    });