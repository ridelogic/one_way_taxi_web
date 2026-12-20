<?php

/*
 * Fleet backend (the OnewayTaxi admin / dispatcher, driver app and passenger app).
 *
 * Fare configuration and bookings live in that system's database. The website has no database connection to it:
 * it calls the admin's web API (FLEET_ADMIN_URL/webapi/db), which reads fares and saves website bookings in the
 * dispatcher's Manage Booking list. Fares use the same rules as the admin "Add Booking" screen.
 */
return [
    // FLEET_MONGO_ENABLED is the older name of the same switch.
    'enabled' => (bool) env('FLEET_ENABLED', env('FLEET_MONGO_ENABLED', false)),

    // Must match WEB_DATA_API_KEY in the admin's application/classes/common_config.php (a dedicated secret).
    'api_key' => env('FLEET_API_KEY', ''),

    // Seconds to wait for one admin API call.
    'api_timeout' => (int) env('FLEET_API_TIMEOUT', 10),

    'node_server' => env('FLEET_NODE_SERVER', ''),
    'subdomain_name' => env('FLEET_SUBDOMAIN_NAME', ''),
    'timezone' => env('FLEET_TIMEZONE', 'Asia/Kolkata'),

    // Company that website bookings belong to (passengers_logs.company_id). 1 = the main company.
    'company_id' => (int) env('FLEET_COMPANY_ID', 1),

    // Overrides the Google key stored in the fleet siteinfo (web_google_map_key). The key must allow this site's domain.
    'google_maps_key' => env('FLEET_GOOGLE_MAPS_KEY', ''),

    // Night / evening / peak surcharges: false = evaluated at the current time (what the admin Add Booking
    // preview does), true = evaluated at the customer's pickup time.
    'surcharge_at_pickup' => (bool) env('FLEET_SURCHARGE_AT_PICKUP', false),

    // Seconds to cache siteinfo settings and the vehicle model list.
    'cache_seconds' => (int) env('FLEET_CACHE_SECONDS', 300),

    // Driver enrollment: the website sends the form to the fleet admin's /driverenroll/submit endpoint, which creates
    // the driver + taxi with the admin's own code, Deactive (status D). The key must match the admin's
    // DRIVER_ENROLL_API_KEY (or WEB_API_KEY when that is not defined).
    'admin_url' => rtrim((string) env('FLEET_ADMIN_URL', ''), '/'),
    'enroll_key' => env('FLEET_ENROLL_KEY', ''),

    // Also create website bookings in MongoDB (dispatcher Manage Booking). The MySQL copy is always kept.
    'push_bookings' => (bool) env('FLEET_PUSH_BOOKINGS', true),
];
