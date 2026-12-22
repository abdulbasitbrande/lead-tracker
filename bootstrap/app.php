<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust the host's reverse proxy (cPanel, Cloudflare, a load balancer) so HTTPS and the visitor's IP address are
        // read correctly. The lead intake rate limit is per IP: only run the app behind a proxy that sets these headers.
        $middleware->trustProxies(at: '*');

        // Signed-out visitors to the team's pages go to the Lead Tracker sign-in
        $middleware->redirectGuestsTo(fn () => route('lead-dashboards.login'));
        // Someone already signed in who opens the sign-in page goes to the dashboards list
        $middleware->redirectUsersTo(fn () => route('lead-dashboards.index'));

        // Sign team members out after 20 minutes without activity (config auth.idle_timeout)
        $middleware->web(append: [\App\Http\Middleware\LogoutIdleUsers::class]);

        $middleware->alias([
            'lead.auth' => \App\Http\Middleware\LeadDashboardAuthenticate::class,
            'lead.cors' => \App\Http\Middleware\LeadIntakeCors::class,
        ]);

        // Lead intake CORS wraps the rate limiter, so a 429 is still readable by the landing page's fetch()
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\LeadIntakeCors::class,
        );

        $middleware->validateCsrfTokens(except: [
            // Landing page forms post leads from other websites (token in the URL; throttled, honeypot-checked)
            'lead-intake/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
