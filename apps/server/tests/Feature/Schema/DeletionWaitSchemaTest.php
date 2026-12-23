<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Migration 003090 (plan-WP-08 decisions 12, 29, 33 and 51; F0): the days between the accept of a deletion and the
 * erasure, as the database itself holds them.
 */

const WAIT_COLUMNS = ['accepted_by', 'switched_off_at', 'erase_after', 'last_notice_at', 'last_notice_to', 'stopped_at', 'stopped_by'];

const WAIT_OFF_AT = '2027-01-10 04:00:00+00';

/** The three columns an accept writes, 60 days. @return array<string, mixed> */
function waitAccepted(array $row = []): array
{
    return $row + ['accepted_by' => User::factory()->kind('staff')->create()->id, 'switched_off_at' => WAIT_OFF_AT, 'erase_after' => '2027-03-11 17:59:59+00'];
}

/** A person with a login and a deletion in $status, never through the factory's switchedOff(). */
function waitDeletion(string $status = 'in_progress', array $row = []): DataRightsRequest
{
    $person = Person::factory()->create();

    return DataRightsRequest::factory()->create($row + ['person_id' => $person->id, 'requested_by' => $person->user_id, 'type' => 'deletion', 'status' => $status]);
}

/** A switched-off person with a login: the request and its mirror on the login, both legal at commit. */
function waitOff(array $row = []): DataRightsRequest
{
    $request = waitDeletion();
    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'switched_off'] + waitAccepted($row));
    DB::table('users')->where('id', $request->requested_by)->update(['status' => 'closed', 'closed_at' => WAIT_OFF_AT]);

    return $request->refresh();
}

/** One UPDATE of a request, by raw values. */
function waitSet(DataRightsRequest $request, array $values): void
{
    DB::table('data_rights_requests')->where('id', $request->id)->update($values);
}

/** The write and the check at commit (the constraint trigger is deferred). */
function waitCommits(Closure $write): Closure
{
    return function () use ($write): void {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
}

const WAIT_CLEAR = ['accepted_by' => null, 'switched_off_at' => null, 'erase_after' => null, 'last_notice_at' => null, 'last_notice_to' => null,
    'stopped_at' => null, 'stopped_by' => null];

describe('the columns of the wait', function (): void {
    it('has the seven columns with their types, the key of the accepting admin and the index of the hourly run', function (): void {
        $types = collect(DB::select("SELECT column_name, udt_name, is_nullable, datetime_precision FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = 'data_rights_requests'"))->keyBy('column_name');

        foreach (['accepted_by' => 'uuid', 'switched_off_at' => 'timestamptz', 'erase_after' => 'timestamptz', 'last_notice_at' => 'timestamptz',
            'stopped_at' => 'timestamptz', 'last_notice_to' => '_uuid', 'stopped_by' => 'text'] as $column => $type) {
            expect($types->has($column))->toBeTrue($column)
                ->and($types[$column]->udt_name)->toBe($type)
                ->and($types[$column]->is_nullable)->toBe('YES');
            if ($type === 'timestamptz') {
                expect($types[$column]->datetime_precision)->toBe(6);
            }
        }
        expect(DB::scalar("SELECT confdeltype FROM pg_constraint WHERE conname = 'data_rights_requests_accepted_by_foreign'"))->toBe('r')
            ->and(DB::scalar("SELECT count(*) FROM pg_indexes WHERE indexname = 'data_rights_requests_accepted_by_index'"))->toBe(1)
            ->and((string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'data_rights_requests_erase_after_index'"))
            ->toContain('(erase_after)')->toContain("WHERE (status = 'switched_off'::text)");
    });

    it('refuses each half-written row by its own CHECK', function (Closure $write, string $constraint): void {
        schemaRefuses($write, $constraint);
    })->with([
        'an export switched off' => [fn () => DataRightsRequest::factory()->create(['type' => 'export', 'status' => 'switched_off'] + waitAccepted()), 'data_rights_requests_switched_off_check'],
        'no accepting admin' => [fn () => waitDeletion('switched_off', waitAccepted(['accepted_by' => null])), 'data_rights_requests_switched_off_check'],
        'no time of the accept' => [fn () => waitDeletion('switched_off', waitAccepted(['switched_off_at' => null])), 'data_rights_requests_switched_off_check'],
        'no last day' => [fn () => waitDeletion('switched_off', waitAccepted(['erase_after' => null])), 'data_rights_requests_switched_off_check'],
        'a stop time without a word' => [fn () => waitSet(waitOff(), ['stopped_at' => WAIT_OFF_AT]), 'data_rights_requests_stopped_check'],
        'a stop word without a time' => [fn () => waitSet(waitOff(), ['stopped_by' => 'legal_hold']), 'data_rights_requests_stopped_check'],
        'a notice time without its receivers' => [fn () => waitSet(waitOff(), ['last_notice_at' => WAIT_OFF_AT]), 'data_rights_requests_last_notice_check'],
        'receivers without a notice time' => [fn () => waitSet(waitOff(), ['last_notice_to' => '{}']), 'data_rights_requests_last_notice_check'],
        'a stop word with a space' => [fn () => waitSet(waitOff(), ['stopped_at' => WAIT_OFF_AT, 'stopped_by' => 'Legal hold']), 'data_rights_requests_stopped_by_check'],
        'an empty stop word' => [fn () => waitSet(waitOff(), ['stopped_at' => WAIT_OFF_AT, 'stopped_by' => '']), 'data_rights_requests_stopped_by_check'],
        'a stop word of 64 letters' => [fn () => waitSet(waitOff(), ['stopped_at' => WAIT_OFF_AT, 'stopped_by' => str_repeat('a', 64)]), 'data_rights_requests_stopped_by_check'],
        'operations accepted by who opened it' => [function (): void {
            $admin = User::factory()->kind('staff')->create()->id;
            DataRightsRequest::factory()->fromOperations()->create(['type' => 'deletion', 'status' => 'switched_off', 'requested_by' => $admin] + waitAccepted(['accepted_by' => $admin]));
        }, 'data_rights_requests_two_people_check'],
    ]);

    it('takes the word of any later module and an empty list of receivers', function (): void {
        schemaAccepts(fn () => waitSet(waitOff(), ['stopped_at' => WAIT_OFF_AT, 'stopped_by' => 'open_critical_alert']));
        schemaAccepts(fn () => waitSet(waitOff(), ['last_notice_at' => WAIT_OFF_AT, 'last_notice_to' => '{}']));
        // Their own request, accepted by an admin: the two people are different by nature, the CHECK asks only of operations.
        schemaAccepts(fn () => DataRightsRequest::factory()->fromOperations()->create(['type' => 'deletion', 'status' => 'switched_off'] + waitAccepted()));
    });

    it('keeps each of the seven columns empty while nothing is switched off, and on every other type', function (string $column, string $type, string $status): void {
        $value = match ($column) {
            'accepted_by' => User::factory()->create()->id,
            'last_notice_to' => [],
            'stopped_by' => 'legal_hold',
            default => WAIT_OFF_AT,
        };
        $pair = match ($column) {
            'last_notice_at' => ['last_notice_to' => []], 'last_notice_to' => ['last_notice_at' => WAIT_OFF_AT],
            'stopped_at' => ['stopped_by' => 'legal_hold'], 'stopped_by' => ['stopped_at' => WAIT_OFF_AT], default => [],
        };

        schemaRefuses(fn () => DataRightsRequest::factory()->create(['type' => $type, 'status' => $status, $column => $value] + $pair), 'data_rights_requests_wait_columns_check');
    })->with(WAIT_COLUMNS)->with([
        ['deletion', 'received'], ['deletion', 'in_progress'], ['deletion', 'waiting_patient'], ['deletion', 'refused'],
        ['export', 'done'], ['correction', 'cancelled'],
    ]);
});

describe('the life of a deletion (decision 29)', function (): void {
    it('goes through the wait, never straight to done', function (string $from, string $to, bool $allowed): void {
        $request = $from === 'switched_off' ? waitOff(['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}']) : waitDeletion($from);
        $values = ['status' => $to] + match (true) {
            $to === 'switched_off' => waitAccepted(),
            $from === 'switched_off' && $to === 'done' => ['closed_at' => '2027-03-12 04:00:00+00'],
            $from === 'switched_off' && $to !== 'cancelled' => WAIT_CLEAR,
            default => [],
        };
        $write = fn () => waitSet($request, $values);

        $allowed ? schemaAccepts($write) : schemaRefuses($write, 'data_rights_requests_transition_guard');
    })->with([
        ['received', 'switched_off', true], ['in_progress', 'switched_off', true], ['waiting_patient', 'switched_off', false],
        ['in_progress', 'done', false], ['received', 'done', false], ['waiting_patient', 'done', false],
        ['in_progress', 'refused', true], ['in_progress', 'waiting_patient', true], ['received', 'in_progress', true],
        ['switched_off', 'cancelled', true], ['switched_off', 'in_progress', true], ['switched_off', 'done', true],
        ['switched_off', 'received', false], ['switched_off', 'waiting_patient', false], ['switched_off', 'refused', false],
        ['refused', 'switched_off', false], ['cancelled', 'switched_off', false], ['done', 'switched_off', false],
    ]);

    it('still lets an export and a correction go from work to done', function (string $type): void {
        $request = DataRightsRequest::factory()->create(['type' => $type, 'status' => 'in_progress']);

        schemaAccepts(fn () => waitSet($request, ['status' => 'done']));
    })->with(['export', 'correction']);

    it('gives at least 14 days, counted from the accept itself', function (): void {
        $short = ['switched_off_at' => WAIT_OFF_AT, 'erase_after' => '2027-01-24 03:59:59.999999+00'];
        $enough = ['switched_off_at' => WAIT_OFF_AT, 'erase_after' => '2027-01-24 04:00:00+00'];

        schemaRefuses(fn () => waitSet(waitDeletion(), ['status' => 'switched_off'] + waitAccepted($short)), 'data_rights_requests_transition_guard');
        schemaRefuses(fn () => waitDeletion('switched_off', waitAccepted($short)), 'data_rights_requests_transition_guard');
        schemaAccepts(fn () => waitSet(waitDeletion(), ['status' => 'switched_off'] + waitAccepted($enough)));
    });

    it('moves the last day later and never earlier, and keeps who accepted and when', function (): void {
        $request = waitOff();

        schemaRefuses(fn () => waitSet($request, ['erase_after' => '2027-03-11 17:59:58+00']), 'data_rights_requests_transition_guard');
        schemaAccepts(fn () => waitSet($request, ['erase_after' => '2027-03-20 17:59:59+00']));
        schemaRefuses(fn () => waitSet($request, ['erase_after' => '2027-03-11 17:59:59+00']), 'data_rights_requests_transition_guard');
        schemaRefuses(fn () => waitSet($request, ['switched_off_at' => '2026-12-10 04:00:00+00']), 'data_rights_requests_transition_guard');
        schemaRefuses(fn () => waitSet($request, ['accepted_by' => User::factory()->create()->id]), 'data_rights_requests_transition_guard');
        // Not around the rule either: the step to done with an earlier last day in the same write.
        waitSet($request, ['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}']);
        schemaRefuses(fn () => waitSet($request, ['status' => 'done', 'erase_after' => '2027-03-10 17:59:59+00', 'closed_at' => '2027-03-12 04:00:00+00']), 'data_rights_requests_transition_guard');
    });

    it('is done only after the last day and three full days after the last notice, by the times of the row', function (array $row, array $values, bool $allowed): void {
        $request = waitOff($row);
        $write = fn () => waitSet($request, ['status' => 'done'] + $values);

        $allowed ? schemaAccepts($write) : schemaRefuses($write, 'data_rights_requests_transition_guard');
    })->with([
        'no last notice' => [[], ['closed_at' => '2027-03-12 04:00:00+00'], false],
        'before the last day' => [['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}'], ['closed_at' => '2027-03-11 17:59:58+00'], false],
        'two days after the notice' => [['last_notice_at' => '2027-03-10 04:00:00+00', 'last_notice_to' => '{}'], ['closed_at' => '2027-03-12 04:00:00+00'], false],
        'three days after the notice' => [['last_notice_at' => '2027-03-10 04:00:00+00', 'last_notice_to' => '{}'], ['closed_at' => '2027-03-13 04:00:00+00'], true],
        'on the last second' => [['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}'], ['closed_at' => '2027-03-11 17:59:59+00'], true],
        'the notice taken away in the same write' => [['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}'],
            ['closed_at' => '2027-03-12 04:00:00+00', 'last_notice_at' => null, 'last_notice_to' => null], false],
        // No time given: the trigger writes now(), and the test's today lies before the last day.
        'without a time of its own' => [['switched_off_at' => '2126-01-10 04:00:00+00', 'erase_after' => '2126-03-11 17:59:59+00', 'last_notice_at' => '2126-03-04 04:00:00+00', 'last_notice_to' => '{}'], [], false],
    ]);

    it('keeps a closed deletion as evidence, the seven columns included', function (): void {
        $request = waitOff();
        waitSet($request, ['status' => 'cancelled']);

        schemaRefuses(fn () => waitSet($request, ['accepted_by' => null]), 'data_rights_requests_transition_guard');
        schemaAccepts(fn () => waitSet($request, ['details_enc' => null]));
        // Deletions that ended before this migration have none of the seven, and stay legal.
        schemaAccepts(fn () => waitDeletion('done'));
    });

    it('counts a switched-off deletion as the one open one', function (): void {
        $request = waitOff();

        schemaRefuses(fn () => DataRightsRequest::factory()->create(['person_id' => $request->person_id, 'type' => 'deletion']), 'data_rights_requests_open_unique');
        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $request->person_id, 'type' => 'export']));
    });
});

describe('the login mirrors the request (decision 51)', function (): void {
    it('ties the word closed to a time, and leaves a locked login either way', function (): void {
        $user = User::factory()->create();

        schemaRefuses(fn () => DB::table('users')->where('id', $user->id)->update(['status' => 'closed']), 'users_status_closed_at_check');
        schemaRefuses(fn () => DB::table('users')->where('id', $user->id)->update(['closed_at' => WAIT_OFF_AT]), 'users_status_closed_at_check');
        schemaAccepts(fn () => DB::table('users')->where('id', $user->id)->update(['status' => 'locked']));
        schemaAccepts(fn () => DB::table('users')->where('id', $user->id)->update(['status' => 'locked', 'closed_at' => WAIT_OFF_AT]));
    });

    it('accepts at commit a login and a request that say the same, and an erased login', function (): void {
        schemaAccepts(waitCommits(fn () => waitOff()));
        schemaAccepts(waitCommits(function (): void {
            $request = waitOff();
            DB::table('users')->where('id', $request->requested_by)->update(['status' => 'locked']);
        }));
        schemaAccepts(waitCommits(function (): void {
            $request = waitOff();
            waitSet($request, ['status' => 'cancelled']);
            DB::table('users')->where('id', $request->requested_by)->update(['status' => 'active', 'closed_at' => null]);
        }));
        schemaAccepts(waitCommits(function (): void {
            $request = waitOff(['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}']);
            waitSet($request, ['status' => 'done', 'closed_at' => '2027-03-12 04:00:00+00']);
            DB::table('users')->where('id', $request->requested_by)->update(['status' => 'erased', 'erased_at' => '2027-03-12 04:00:00+00', 'email' => null]);
        }));
    });

    it('refuses at commit every way the two could differ', function (Closure $write): void {
        schemaRefuses(waitCommits($write), 'users_closed_with_deletion_guard');
    })->with([
        'a request off, the login open' => [function (): void {
            waitSet(waitDeletion(), ['status' => 'switched_off'] + waitAccepted());
        }],
        'a login closed with no request' => [function (): void {
            DB::table('users')->where('id', Person::factory()->create()->user_id)->update(['status' => 'closed', 'closed_at' => WAIT_OFF_AT]);
        }],
        'a locked login keeps the time of an ended request' => [function (): void {
            $request = waitOff();
            waitSet($request, ['status' => 'cancelled']);
            DB::table('users')->where('id', $request->requested_by)->update(['status' => 'locked']);
        }],
        'the login opened alone' => [function (): void {
            DB::table('users')->where('id', waitOff()->requested_by)->update(['status' => 'active', 'closed_at' => null]);
        }],
        'the request ended alone' => [function (): void {
            waitSet(waitOff(), ['status' => 'cancelled']);
        }],
        'an erased login whose deletion still waits' => [function (): void {
            DB::table('users')->where('id', waitOff()->requested_by)->update(['status' => 'erased', 'erased_at' => WAIT_OFF_AT, 'email' => null]);
        }],
        'the request deleted' => [function (): void {
            DB::table('data_rights_requests')->where('id', waitOff()->id)->delete();
        }],
        'a switched-off dependant gets an open login' => [function (): void {
            $child = Person::factory()->dependant()->create();
            DataRightsRequest::factory()->create(['person_id' => $child->id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted());
            DB::table('persons')->where('id', $child->id)->update(['user_id' => User::factory()->create()->id]);
        }],
    ]);

    it('checks no dependant and no login of another kind', function (): void {
        schemaAccepts(waitCommits(function (): void {
            DataRightsRequest::factory()->create(['person_id' => Person::factory()->dependant()->create()->id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted());
        }));
        schemaAccepts(waitCommits(fn () => User::factory()->kind('staff')->create(['status' => 'closed', 'closed_at' => WAIT_OFF_AT])));
    });

    it('makes a whole switched-off person in one factory state', function (): void {
        $request = null;
        schemaAccepts(waitCommits(function () use (&$request): void {
            $request = DataRightsRequest::factory()->switchedOff()->create();
        }));
        $user = User::query()->findOrFail(Person::query()->findOrFail($request->person_id)->user_id);

        expect($request->refresh()->type)->toBe('deletion')->and($request->status)->toBe('switched_off')
            ->and($request->accepted_by)->not->toBeNull()->and($request->accepted_by)->not->toBe($request->requested_by)
            ->and($request->erase_after->greaterThanOrEqualTo($request->switched_off_at->addDays(14)))->toBeTrue()
            ->and($request->last_notice_to)->toBeNull()
            ->and($user->status)->toBe('closed')->and($user->closed_at)->not->toBeNull();

        $child = Person::factory()->dependant()->create();
        schemaAccepts(waitCommits(fn () => DataRightsRequest::factory()->switchedOff()->create(['person_id' => $child->id])));
        $locked = Person::factory()->create();
        DB::table('users')->where('id', $locked->user_id)->update(['status' => 'locked']);
        schemaAccepts(waitCommits(fn () => DataRightsRequest::factory()->switchedOff()->create(['person_id' => $locked->id])));
        expect(User::query()->findOrFail($locked->user_id)->status)->toBe('locked');
    });
});

describe('a switched-off adult is no active adult (decision 12)', function (): void {
    it('does not let the other parent leave while one is off, and counts the off one again after a keep', function (): void {
        $group = FamilyGroup::factory()->create();
        $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        $aunt = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id]);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id]);
        $off = DataRightsRequest::factory()->switchedOff()->create(['person_id' => $holder->person_id]);

        schemaRefuses(fn () => DB::table('family_members')->where('id', $aunt->id)->update(['left_at' => now()]), 'last-adult rule');
        waitSet($off, ['status' => 'cancelled']);
        schemaAccepts(fn () => DB::table('family_members')->where('id', $aunt->id)->update(['left_at' => now()]));
    });

    it('refuses to switch off the last adult in use of a family with dependants, by an UPDATE and by an INSERT (review RW8F0, M3)', function (): void {
        $group = FamilyGroup::factory()->create();
        $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id]);
        $asker = Person::query()->findOrFail($holder->person_id)->user_id;
        $asked = DataRightsRequest::factory()->create(['person_id' => $holder->person_id, 'requested_by' => $asker, 'type' => 'deletion', 'status' => 'in_progress']);
        $off = fn () => waitSet($asked, ['status' => 'switched_off'] + waitAccepted());

        schemaRefuses($off, 'last-adult rule');
        schemaRefuses(function () use ($asked): void {
            waitSet($asked, ['status' => 'cancelled']);
            DataRightsRequest::factory()->create(['person_id' => $asked->person_id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted());
        }, 'last-adult rule');

        // A dependant is no adult, and a family without dependants needs nobody.
        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $child->person_id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted()));
        $aunt = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id]);
        schemaAccepts($off);
        schemaRefuses(fn () => DataRightsRequest::factory()->create(['person_id' => $aunt->person_id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted()), 'last-adult rule');
        DB::table('family_members')->where('id', $child->id)->update(['left_at' => now()]);
        schemaAccepts(fn () => DataRightsRequest::factory()->create(['person_id' => $aunt->person_id, 'type' => 'deletion', 'status' => 'switched_off'] + waitAccepted()));
    });

    it('still counts the members who are off against the limit, and their children as children', function (): void {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 3]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        $aunt = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id]);
        $child = FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id]);
        DataRightsRequest::factory()->switchedOff()->create(['person_id' => $aunt->person_id]);
        DataRightsRequest::factory()->switchedOff()->create(['person_id' => $child->person_id]);
        $holder = FamilyMember::query()->where('family_group_id', $group->id)->where('member_role', 'holder')->sole();

        schemaRefuses(fn () => FamilyMember::factory()->adult()->create(['family_group_id' => $group->id]), 'family member limit');
        schemaRefuses(fn () => DB::table('family_members')->where('id', $holder->id)->update(['left_at' => now()]), 'last-adult rule');
    });
});

describe('down() and up() again, with rows inside', function (): void {
    it('opens every account again, keeps the finished deletions, and comes back', function (): void {
        $rows = [];
        foreach (['received', 'in_progress', 'waiting_patient', 'refused', 'cancelled', 'done'] as $status) {
            $rows[$status] = waitDeletion($status);
        }
        $rows['switched_off'] = waitOff(['last_notice_at' => WAIT_OFF_AT, 'last_notice_to' => '{}', 'stopped_at' => WAIT_OFF_AT, 'stopped_by' => 'failed']);
        $rows['locked'] = waitOff();
        DB::table('users')->where('id', $rows['locked']->requested_by)->update(['status' => 'locked']);
        $rows['ended'] = waitOff(['last_notice_at' => '2027-03-04 04:00:00+00', 'last_notice_to' => '{}']);
        waitSet($rows['ended'], ['status' => 'done', 'closed_at' => '2027-03-12 04:00:00+00']);
        DB::table('users')->where('id', $rows['ended']->requested_by)->update(['status' => 'erased', 'erased_at' => WAIT_OFF_AT, 'email' => null]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration = require database_path('migrations/2026_12_22_003090_add_deletion_wait.php');

        $migration->down();

        $status = fn (string $key): string => (string) DB::table('data_rights_requests')->where('id', $rows[$key]->id)->value('status');
        $login = fn (string $key): array => (array) DB::table('users')->where('id', $rows[$key]->requested_by)->first(['status', 'closed_at']);
        expect(array_map($status, array_combine(array_keys($rows), array_keys($rows))))->toBe([
            'received' => 'received', 'in_progress' => 'in_progress', 'waiting_patient' => 'waiting_patient', 'refused' => 'refused',
            'cancelled' => 'cancelled', 'done' => 'done', 'switched_off' => 'in_progress', 'locked' => 'in_progress', 'ended' => 'done',
        ])
            ->and($login('switched_off'))->toBe(['status' => 'active', 'closed_at' => null])
            ->and($login('locked'))->toBe(['status' => 'locked', 'closed_at' => null])
            ->and($login('ended')['status'])->toBe('erased')
            ->and(array_filter(WAIT_COLUMNS, fn (string $column): bool => Schema::hasColumn('data_rights_requests', $column)))->toBe([])
            ->and((string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'data_rights_requests_open_unique'"))->not->toContain('switched_off')
            ->and((string) DB::scalar("SELECT prosrc FROM pg_proc WHERE proname = 'family_members_last_adult_guard'"))->toContain('family member limit')->not->toContain('switched_off');
        // The trigger of 003060 stands again: a deletion goes from work to done, a closed one stays closed.
        schemaRefuses(fn () => waitSet($rows['done'], ['status' => 'received']), 'data_rights_requests_transition_guard');
        schemaAccepts(fn () => waitSet($rows['in_progress'], ['status' => 'done']));
        schemaRefuses(fn () => DB::table('data_rights_requests')->insert(['id' => (string) Str::uuid7(), 'person_id' => $rows['received']->person_id, 'requested_by' => $rows['received']->requested_by, 'type' => 'deletion', 'status' => 'switched_off', 'due_at' => now()]), 'data_rights_requests_status_check');

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration->up();

        expect(array_filter(WAIT_COLUMNS, fn (string $column): bool => ! Schema::hasColumn('data_rights_requests', $column)))->toBe([])
            ->and($status('ended'))->toBe('done');
        schemaAccepts(waitCommits(fn () => waitOff()));
        schemaRefuses(waitCommits(fn () => waitSet(waitOff(), ['status' => 'cancelled'])), 'users_closed_with_deletion_guard');
    });

    it('stops on a patient login that is closed or locked with a time and no deletion: its own check would block that login for ever (review RW8F0, L2)', function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration = require database_path('migrations/2026_12_22_003090_add_deletion_wait.php');
        $migration->down();
        $closed = User::factory()->create(['status' => 'closed', 'closed_at' => CarbonImmutable::parse(WAIT_OFF_AT)]);
        $locked = User::factory()->create(['status' => 'locked', 'closed_at' => CarbonImmutable::parse(WAIT_OFF_AT)]);
        $staff = User::factory()->kind('staff')->create(['status' => 'closed', 'closed_at' => CarbonImmutable::parse(WAIT_OFF_AT)]);
        $message = '';

        try {
            DB::transaction(fn () => $migration->up());
        } catch (QueryException $refused) {
            $message = $refused->getMessage();
        }
        expect($message)->toContain('2 logins')->toContain($closed->id)->toContain($locked->id)->not->toContain($staff->id);

        // Repaired as the message asks, the migration runs.
        DB::table('users')->whereIn('id', [$closed->id, $locked->id])->update(['status' => 'active', 'closed_at' => null]);
        $migration->up();
        expect(Schema::hasColumn('data_rights_requests', 'erase_after'))->toBeTrue();
    });

    it('stops with the count and the ids when a login already breaks the rule, and changes no row', function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration = require database_path('migrations/2026_12_22_003090_add_deletion_wait.php');
        $migration->down();
        $closed = User::factory()->kind('staff')->create(['status' => 'closed']);
        $active = User::factory()->create(['closed_at' => CarbonImmutable::parse(WAIT_OFF_AT)]);
        $message = '';

        try {
            DB::transaction(fn () => $migration->up());
        } catch (QueryException $refused) {
            $message = $refused->getMessage();
        }

        expect($message)->toContain('2 logins')->toContain($closed->id)->toContain($active->id)
            ->and(DB::table('users')->where('id', $closed->id)->value('status'))->toBe('closed');
    });
});
