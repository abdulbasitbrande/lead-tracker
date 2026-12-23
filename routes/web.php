<?php

use App\Http\Controllers\AppManifestController;
use App\Http\Controllers\LeadDashboard\ExportController;
use App\Http\Controllers\LeadDashboard\IntakeController;
use App\Http\Controllers\LeadDashboard\LoginController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\LeadDashboard\OpenClientDashboardController;
use App\Services\LeadDashboard\LeadAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

/*
| Lead Tracker has three sets of pages (docs/lead-dashboards.md):
|   /lead-dashboards        the agency's team: create client dashboards, work their leads, manage logins
|   /lead-dashboard/{slug}  a client's own dashboard, with its own sign-in
|   /lead-intake/{token}    where landing pages post leads (public, no session)
*/

Route::redirect('/', '/lead-dashboards')->name('home');

// "Still here": the idle timer (layouts/partials/idle-logout) sends this while a team member uses the mouse or keyboard,
// so someone working inside one page is not signed out after 20 minutes (LogoutIdleUsers)
Route::post('/session/active', fn () => response()->noContent())->middleware(['auth', 'throttle:30,1'])->name('session.active');

// The current page token for open tabs (layouts/partials/keep-session-fresh): they fetch it when shown again
Route::get('/session/token', fn () => response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store, private'))
    ->middleware('throttle:60,1')->name('session.token');

// Uploaded pictures: team members' photos, the agency's logo and icon (MediaController)
Route::get('/media/{path}', MediaController::class)->where('path', '(avatars|branding)/[A-Za-z0-9._-]+')->name('media');

// Add to Home Screen (AppManifestController): the team's app, and below one per client dashboard
Route::get('/app.webmanifest', AppManifestController::class)->name('app.manifest');

// --- The agency's team (guard "web"). Each page checks the person's role (LeadDashboardAccess). ---
Route::middleware(['auth'])->group(function () {
    Volt::route('/lead-dashboards', 'lead-dashboards.index')->name('lead-dashboards.index');
    // Who runs them: Admins (every client) and Members / RMs (their clients only)
    Volt::route('/lead-dashboards/users', 'lead-dashboards.users')->name('lead-dashboards.users');
    // Everything the team did (admins only)
    Volt::route('/lead-dashboards/activity', 'lead-dashboards.activity')->name('lead-dashboards.activity');
    // Who signed in, and who tried to (admins only)
    Volt::route('/lead-dashboards/sign-ins', 'lead-dashboards.sign-ins')->name('lead-dashboards.sign-ins');
    // The agency's name, logo, icon and privacy policy link as clients see them (admins only)
    Volt::route('/lead-dashboards/branding', 'lead-dashboards.branding')->name('lead-dashboards.branding');
    // The signed-in person's own name, email, photo and password
    Volt::route('/lead-dashboards/account', 'lead-dashboards.account')->name('profile');
    Volt::route('/lead-dashboards/{leadDashboard}', 'lead-dashboards.show')->whereNumber('leadDashboard')->name('lead-dashboards.show');
    // "Open": straight into the client's dashboard, no client password (LeadDashboard\OpenClientDashboardController)
    Route::post('/lead-dashboards/{leadDashboard}/open', OpenClientDashboardController::class)
        ->whereNumber('leadDashboard')->middleware('throttle:30,1')->name('lead-dashboards.open');
    Route::get('/lead-dashboards/{leadDashboard}/export/{format}', [ExportController::class, 'admin'])
        ->whereNumber('leadDashboard')->whereIn('format', ['csv', 'xlsx', 'docx'])->middleware('throttle:20,1')->name('lead-dashboards.export');
});

// --- Lead intake: landing page forms post here, usually with fetch() (AJAX). The dashboard's secret token is the only
// key (no session, CSRF exempt); throttled per IP. lead.cors lets the landing page read the JSON answer (outside the
// throttle so a 429 is readable). ---
Route::post('/lead-intake/{token}', [IntakeController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware(['lead.cors', 'throttle:lead-intake'])->name('lead-intake.store');
Route::options('/lead-intake/{token}', [IntakeController::class, 'options'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('lead.cors')->name('lead-intake.preflight');
Route::get('/lead-intake/{token}/snippet.js', [IntakeController::class, 'snippet'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:120,1')->name('lead-intake.snippet');
Route::get('/lead-intake/{token}/thanks', [IntakeController::class, 'thanks'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1')->name('lead-intake.thanks');

// --- A client's own lead dashboard (guard "lead_dashboard"), separate sign-in per dashboard ---
Route::prefix('lead-dashboard/{slug}')->where(['slug' => '[a-z0-9\-]+'])->name('lead-portal.')->group(function () {
    Volt::route('/login', 'lead-portal.login')->name('login');
    Route::get('/app.webmanifest', AppManifestController::class)->name('manifest');
    // A normal form post: some hosts strip cookies from Livewire responses
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:20,1')->name('login.post');

    Route::middleware(['lead.auth'])->group(function () {
        Volt::route('/', 'lead-portal.overview')->name('home');
        Volt::route('/reports', 'lead-portal.reports')->name('reports');
        Volt::route('/leads', 'lead-portal.leads.index')->name('leads.index');
        // No separate lead page: links to a lead (older emails and alerts) open the sheet showing that lead
        Route::get('/leads/{lead}', fn (string $slug, int $lead) => redirect()->route('lead-portal.leads.index', [$slug, 'lead' => $lead]))
            ->whereNumber('lead')->name('leads.show');
        Volt::route('/activity', 'lead-portal.activity')->name('activity');
        Volt::route('/tasks', 'lead-portal.tasks')->name('tasks');
        Volt::route('/team', 'lead-portal.team')->name('team');
        Volt::route('/account', 'lead-portal.account')->name('account');
        Route::get('/export/{format}', [ExportController::class, 'client'])
            ->whereIn('format', ['csv', 'xlsx', 'docx'])->middleware('throttle:20,1')->name('export');
        Route::post('/logout', function (Request $request, string $slug) {
            auth('lead_dashboard')->logout();
            $request->session()->forget(LeadAudit::OPENER);
            // A team member signed in in the same browser (an admin who used Open) keeps the page token their other
            // tabs use; rotating it would make those tabs answer "419 Page expired"
            if (! auth('web')->check()) {
                $request->session()->regenerateToken();
            }

            return redirect()->route('lead-portal.login', $slug);
        })->name('logout');
    });
});

require __DIR__ . '/auth.php';
