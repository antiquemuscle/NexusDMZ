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
];
