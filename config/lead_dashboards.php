<?php

/*
| Client Lead Dashboards (docs/lead-dashboards.md)
*/
return [
    // The same form submission (same name, email, phone, service and message) again within this many
    // minutes is treated as a double submit and saved once
    'dedupe_minutes' => (int) env('LEAD_DASHBOARD_DEDUPE_MINUTES', 30),

    // Landing page posts allowed per minute from one IP address to one dashboard
    'rate_limit_per_minute' => (int) env('LEAD_DASHBOARD_RATE_LIMIT', 20),

    // Largest CSV / Excel file accepted by the lead import, in kilobytes
    'import_max_kb' => 10240,
];
