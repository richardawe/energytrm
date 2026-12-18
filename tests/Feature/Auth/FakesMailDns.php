<?php

namespace Tests\Feature\Auth;

use App\Support\EmailAddressChecker;

/**
 * Tests must not depend on real DNS. Every domain "has a mail host"
 * except ones containing "no-mx".
 */
trait FakesMailDns
{
    protected function fakeMailDns(): void
    {
        $this->app->instance(
            EmailAddressChecker::class,
            new EmailAddressChecker(fn (string $domain): bool => ! str_contains($domain, 'no-mx'))
        );
    }
}
