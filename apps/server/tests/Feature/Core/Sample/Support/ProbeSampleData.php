<?php

declare(strict_types=1);

namespace Tests\Feature\Core\Sample\Support;

use App\Core\Sample\SampleData;
use App\Core\Sample\SampleTally;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Test-only sample data: writes two rows per seed into the temp table sample_probe (made by the test),
 * removes its own on reset, and logs the call order. With $fail it throws after writing.
 */
final class ProbeSampleData implements SampleData
{
    /** @var list<string> */
    public static array $calls = [];

    public function __construct(private readonly string $name, private readonly bool $fail = false) {}

    public function seed(SampleTally $tally): void
    {
        self::$calls[] = "seed {$this->name}";
        DB::table('sample_probe')->insert([['owner' => $this->name], ['owner' => $this->name]]);
        $tally->add('sample_probe', 2);
        $tally->setLoginsFile('storage/app/private/sample/test-logins.csv');

        if ($this->fail) {
            throw new RuntimeException("probe {$this->name} broke");
        }
    }

    public function reset(SampleTally $tally): void
    {
        self::$calls[] = "reset {$this->name}";
        $tally->add('sample_probe', DB::table('sample_probe')->where('owner', $this->name)->delete());
    }
}
