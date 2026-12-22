<?php

/*
| Names and icon shown on the sign-in pages and browser tabs (App\Support\Branding). An admin can set them on
| Lead Dashboards → Branding instead; what is saved there wins over these.
*/
return [
    // The agency running Lead Tracker, as its clients know it
    'agency' => env('BRAND_AGENCY_NAME') ?: env('APP_NAME', 'Lead Tracker'),

    // A file under public/ or a full URL
    'favicon' => env('BRAND_FAVICON', 'favicon.ico'),

    // Optional logo for the sign-in pages: a file under public/ or a full URL
    'logo' => env('BRAND_LOGO'),

    // Optional link to the agency's privacy policy (a full URL), shown under the password reset forms
    'privacy_url' => env('BRAND_PRIVACY_URL'),
];
