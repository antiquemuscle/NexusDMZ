<?php

return [
    /*
     * What this DMZ is (intent/36, user 2026-12-12). "cluster" is the Sun or a
     * satellite (the Sun key decides which); "instructor" is the instructor
     * DMZ: field instructors and their kiosks only, built from the same code
     * with its own pages and API switched on and the school, console and
     * enrollment ones switched off.
     */
    'kind' => env('DMZ_KIND', 'cluster'),

    // The day of the classes: "today" for dispatch and the instructor's pages is the
    // school's day, not UTC's (after 6 PM Central UTC is already tomorrow).
    'local_timezone' => env('DMZ_LOCAL_TIMEZONE', 'America/Chicago'),
];
