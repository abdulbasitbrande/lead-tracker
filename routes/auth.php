<?php

use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\LeadDashboard\AdminLoginController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

/*
| The agency team's sign-in, sign-out and password reset. Clients sign in on their own dashboard's page
| (routes/web.php, lead-portal.login).
*/

Route::middleware('guest')->group(function () {
    Volt::route('lead-dashboards/login', 'pages.auth.lead-login')
        ->name('lead-dashboards.login');

    Route::post('lead-dashboards/login', [AdminLoginController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('lead-dashboards.login.post');

    // The framework and password reset emails look for a route called "login"
    Route::redirect('login', '/lead-dashboards/login')->name('login');

    Volt::route('forgot-password', 'pages.auth.forgot-password')
        ->name('password.request');

    Volt::route('reset-password/{token}', 'pages.auth.reset-password')
        ->name('password.reset');
});

Route::post('/logout', LogoutController::class)->name('logout');
