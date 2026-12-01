<?php

namespace Tests;

/**
 * The TestCase the installed packages' mounted Browser suites boot with (tests/Pest.php, frame-foundation 120).
 *
 * Their account flows drive registration: beam-accounts' TeamsPagesTest provisions a team-of-one through `/register`.
 * This starter's registration door is closed by default (config/beam/accounts.php), and a closed door mounts no
 * `/register`, so the request falls through to the `Route::beamUxSite()` catch-all and 404s. The suite opens the door
 * the way the starter's own registration tests do; the host's default stays closed.
 *
 * The client half of the door is fixed at build time (resources/js/beam.ts registers the register island only when
 * VITE_ACCOUNT_REGISTRATION is 'open'), so the assets these suites drive are built with the door open too:
 * `ACCOUNT_REGISTRATION=open pnpm exec vite build` before `pest --testsuite=Browser`.
 */
abstract class MountedBrowserTestCase extends TestCase
{
    protected ?string $accountRegistration = 'open';
}
