<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\DataRights\PersonDataMap;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;

/**
 * Fixtures of the days between the accept of a deletion and the erasure (WP-08 group F). A class, not Pest helper
 * functions, so F0, F1 and F2 use the same ones.
 */
final class DeletionFixtures
{
    /** An accepted deletion: the request `switched_off` and, for a person with a login, the login `closed`. @param array<string, mixed> $row */
    public static function off(Person $person, ?User $askedBy = null, array $row = []): DataRightsRequest
    {
        if ($askedBy !== null) {
            $row['requested_by'] = $askedBy->id;
        }
        $request = DataRightsRequest::factory()->switchedOff()->create($row + ['person_id' => $person->id]);
        app()->forgetScopedInstances();

        return $request->refresh();
    }

    /** The step-up of a request, for a test that calls an Action itself: the session of PeopleFixtures::web() is read by the routes only. */
    public static function steppedUp(): void
    {
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
    }

    /** A deletion request operations are working on (the state an accept starts from). @param array<string, mixed> $row */
    public static function asked(Person $person, User $askedBy, array $row = []): DataRightsRequest
    {
        return DataRightsRequest::factory()->create($row + [
            'person_id' => $person->id, 'requested_by' => $askedBy->id, 'type' => 'deletion', 'status' => 'in_progress',
        ])->refresh();
    }

    /**
     * Every row of the person-data map is handled, except the named columns. The real map says so only when each work
     * package has built its part (decision 31), and until then every deletion is refused.
     */
    public static function everythingIsBuilt(string ...$except): void
    {
        $data = require database_path('data/person-data-map.php');
        foreach ($data['rows'] as $column => $row) {
            $data['rows'][$column]['implemented'] = ! in_array($column, $except, true);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'f0-map-');
        file_put_contents($path, '<?php return '.var_export($data, true).';');
        $map = new PersonDataMap($path);
        $map->rows();
        unlink($path);
        app()->instance(PersonDataMap::class, $map);
    }
}
