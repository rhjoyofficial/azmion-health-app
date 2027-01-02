<?php

declare(strict_types=1);

use App\Core\State\StatusChangedOutsideTransition;
use App\Core\State\TransitionRefused;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Core\KitTicket;
use Tests\Fixtures\Core\KitTicketStatus;
use Tests\Fixtures\Core\KitTicketWithBrokenHistory;

beforeEach(function (): void {
    KitTicket::createTables();
    $this->clock = TestClock::install('2027-03-01 08:15:30.250000');
});

function kitHistory(string $ticketId): array
{
    return DB::table('kit_ticket_status_history')
        ->where('kit_ticket_id', $ticketId)
        ->orderBy('changed_at')->orderBy('id')
        ->get(['from_status', 'to_status', 'changed_by', 'reason', 'changed_at'])
        ->map(fn ($row) => (array) $row)
        ->all();
}

it('moves the status, saves pending changes and writes one history row at clock time', function (): void {
    $actor = User::factory()->create();
    $ticket = KitTicket::create(['status' => 'open']);

    $ticket->note = 'patient asked to cancel';
    $ticket->transitionTo('cancelled', 'asked by phone', $actor);

    expect($ticket->status)->toBe('cancelled')
        ->and($ticket->isDirty())->toBeFalse()
        ->and(DB::table('kit_tickets')->where('id', $ticket->id)->first(['status', 'note']))
        ->toEqual((object) ['status' => 'cancelled', 'note' => 'patient asked to cancel'])
        ->and(kitHistory($ticket->id))->toBe([[
            'from_status' => 'open',
            'to_status' => 'cancelled',
            'changed_by' => $actor->id,
            'reason' => 'asked by phone',
            'changed_at' => '2027-03-01 08:15:30.25+00',
        ]]);
});

it('keeps one row per move, in order, and accepts enums', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);

    $ticket->transitionTo(KitTicketStatus::InProgress);
    $this->clock->advance('5 minutes');
    $ticket->transitionTo('done');

    expect(array_map(fn (array $row) => [$row['from_status'], $row['to_status']], kitHistory($ticket->id)))
        ->toBe([['open', 'in_progress'], ['in_progress', 'done']])
        ->and(kitHistory($ticket->id)[1]['changed_by'])->toBeNull();
});

it('refuses a move outside the map and changes nothing', function (string $from, string $to): void {
    $ticket = KitTicket::create(['status' => 'open']);
    if ($from !== 'open') {
        $ticket->transitionTo('in_progress');
        $ticket->transitionTo($from);
    }
    $rowsBefore = count(kitHistory($ticket->id));
    $ticket->note = 'unsaved';

    expect(fn () => $ticket->transitionTo($to))->toThrow(TransitionRefused::class);

    expect(DB::table('kit_tickets')->where('id', $ticket->id)->value('status'))->toBe($from)
        ->and(DB::table('kit_tickets')->where('id', $ticket->id)->value('note'))->toBeNull()
        ->and(count(kitHistory($ticket->id)))->toBe($rowsBefore)
        ->and($ticket->status)->toBe($from)
        ->and($ticket->note)->toBe('unsaved');
})->with([
    'skip a step' => ['open', 'done'],
    'leave a final status' => ['done', 'open'],
    'to the same status' => ['open', 'open'],
    'to an unknown status' => ['open', 'archived'],
]);

it('decides on the database value, not a stale copy in memory', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);
    $stale = KitTicket::query()->findOrFail($ticket->id);

    $ticket->transitionTo('cancelled');

    expect(fn () => $stale->transitionTo('in_progress'))->toThrow(TransitionRefused::class)
        ->and(DB::table('kit_tickets')->where('id', $ticket->id)->value('status'))->toBe('cancelled');
});

it('writes the new status even when a stale copy already holds that value', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);
    $stale = KitTicket::query()->findOrFail($ticket->id); // holds "open"
    $ticket->transitionTo('in_progress');

    $stale->transitionTo('open'); // in_progress -> open is allowed; memory already said "open"

    expect(DB::table('kit_tickets')->where('id', $ticket->id)->value('status'))->toBe('open')
        ->and(count(kitHistory($ticket->id)))->toBe(2);
});

it('rolls the status back when the history row cannot be written', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);
    $broken = KitTicketWithBrokenHistory::query()->findOrFail($ticket->id);

    expect(fn () => $broken->transitionTo('in_progress'))->toThrow(QueryException::class);

    expect(DB::table('kit_tickets')->where('id', $ticket->id)->value('status'))->toBe('open')
        ->and($broken->status)->toBe('open')
        ->and($broken->isDirty())->toBeFalse()
        ->and(kitHistory($ticket->id))->toBe([]);
});

it('refuses a status set by assignment and saves nothing', function (Closure $change): void {
    $ticket = KitTicket::create(['status' => 'open']);

    expect(fn () => $change($ticket))->toThrow(StatusChangedOutsideTransition::class)
        ->and(DB::table('kit_tickets')->where('id', $ticket->id)->value('status'))->toBe('open')
        ->and(kitHistory($ticket->id))->toBe([]);
})->with([
    'property then save' => [function (KitTicket $t): void {
        $t->status = 'done';
        $t->save();
    }],
    'update()' => [fn (KitTicket $t) => $t->update(['status' => 'in_progress'])],
    'fill then save' => [fn (KitTicket $t) => $t->fill(['status' => 'cancelled'])->save()],
]);

it('still saves other changes normally', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);

    $ticket->update(['note' => 'called back']);

    expect(DB::table('kit_tickets')->where('id', $ticket->id)->value('note'))->toBe('called back');
});

it('refuses to create a record in a status it may not start in', function (?string $status): void {
    expect(fn () => KitTicket::create(['status' => $status]))->toThrow(StatusChangedOutsideTransition::class)
        ->and(DB::table('kit_tickets')->count())->toBe(0);
})->with(['done', 'in_progress', null]);

it('leaves the history append-only in the database', function (): void {
    $ticket = KitTicket::create(['status' => 'open']);
    $ticket->transitionTo('in_progress');

    expect(fn () => DB::table('kit_ticket_status_history')->update(['reason' => 'rewritten']))
        ->toThrow(QueryException::class, 'append-only');
});

it('answers a refused move over HTTP as a 409 problem', function (): void {
    $response = (new TransitionRefused(KitTicket::class, 'done', 'open'))
        ->render(Request::create('/api/v1/bookings/1/cancel', 'POST'));

    expect($response->getStatusCode())->toBe(409)
        ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and($response->getData(true))->toMatchArray([
            'status' => 409,
            'code' => 'status_transition_refused',
            'instance' => '/api/v1/bookings/1/cancel',
        ]);
});
