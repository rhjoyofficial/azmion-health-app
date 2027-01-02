<?php

namespace Tests;

use App\Core\Files\Scan\Scanner;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use PDO;
use Tests\Support\AsksInUtc;
use Tests\Support\ReleasesSavepoints;
use Tests\Support\StandsInATransaction;
use Tests\Support\TestScanner;

abstract class TestCase extends BaseTestCase
{
    use AsksInUtc;
    use ReleasesSavepoints;
    use StandsInATransaction;

    /**
     * Symfony keeps the trusted host patterns in a static. The framework's TrustHosts middleware sets them only outside
     * `local` and the tests, so a test that switches to production and sends a request leaves them behind, and a later
     * test of the same process that sends another host (TrustedProxiesTest's X-Forwarded-Host) is refused with 400.
     * Every test starts with none, whatever ran before it in this process.
     */
    protected function setUp(): void
    {
        Request::setTrustedHosts([]);

        parent::setUp();

        // No test talks to a real scanner. The ones about scanning put FakeClamd here, or switch this one off.
        $this->app->instance(Scanner::class, new TestScanner);
        $this->releaseSavepoints();
        $this->standInATransaction();
        $this->watchZones();
    }

    /** Runs at the end of every test that is green so far: see AsksInUtc. */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        if (($found = $this->takeNotAskedInUtc()) !== []) {
            self::fail("The database was given a moment that is not in UTC and reads it as if it were (call ->utc()):\n".implode("\n", array_unique($found)));
        }
    }

    /**
     * Laravel closes its connections after every test, but a PDO that a race test keeps on itself ($this->a) stays open
     * until PHP collects its garbage. In a long run that comes too seldom: PostgreSQL has 100 places, and with all of them
     * taken every later test fails with "too many clients already". So the test lets go of them here.
     * tests/Feature/Core/Database/ConnectionsLeftBehindTest.php holds this promise.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach (get_object_vars($this) as $name => $value) {
                if (self::holdsPdo($value)) {
                    unset($this->{$name});
                }
            }
        }
    }

    private static function holdsPdo(mixed $value): bool
    {
        return $value instanceof PDO || (is_array($value) && array_any($value, self::holdsPdo(...)));
    }

    /**
     * Symfony's test request adds `Accept-Language: en-us,en;q=0.5` to every call. A real app call that sends no such
     * header has none, and since plan-WP-07 B-N6 the header decides the language of an /api/v1 answer. So a test call
     * carries the header only when the test sets it (as a header of the call, with withHeaders() or as a server variable).
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (! array_key_exists('HTTP_ACCEPT_LANGUAGE', $server) && ! array_key_exists('HTTP_ACCEPT_LANGUAGE', $this->serverVariables)) {
            $server['HTTP_ACCEPT_LANGUAGE'] = null;
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
