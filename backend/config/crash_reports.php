<?php

return [

    /*
     * Where the panel's own errors go once an administrator has said yes: the address (DSN) of a project
     * in GlitchTip or Sentry. It holds a public key that can only hand in reports, not read them.
     *
     * An empty CRASH_REPORTS_DSN switches the feature off for good: the panel then never asks and never sends.
     */
    'dsn' => env('CRASH_REPORTS_DSN', 'https://b2305bf5499d4c758a8f65a162f78240@reports.serveravatar.ai/1'),

    // Reports a panel sends within a day. An error that repeats goes out once a day, with a counter.
    'per_day' => 20,

    // Of those, how many may be crashed pages: the browser of any signed-in user can hand one in.
    'pages_per_day' => 5,

    // … and how many of one user: the others' crashes have to get through as well.
    'pages_per_user' => 2,

    // How long the panel lists what it has sent. The receiving side deletes after the same time.
    'keep_days' => 90,

    // How long an undeliverable report is tried again before it is given up.
    'give_up_days' => 7,

];
