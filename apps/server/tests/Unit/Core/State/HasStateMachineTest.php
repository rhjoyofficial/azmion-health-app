<?php

declare(strict_types=1);

use App\Core\State\StatusChangedOutsideTransition;
use Tests\Fixtures\Core\KitTicket;
use Tests\Fixtures\Core\KitTicketStatus;

it('allows only the moves in the map', function (string $from, string $to, bool $allowed): void {
    expect((new KitTicket)->canMoveStatus($from, $to))->toBe($allowed);
})->with([
    ['open', 'in_progress', true],
    ['open', 'cancelled', true],
    ['in_progress', 'done', true],
    ['in_progress', 'open', true],
    ['open', 'done', false],
    ['open', 'open', false],
    ['done', 'open', false],
    ['cancelled', 'open', false],
    ['nonsense', 'open', false],
    ['open', 'nonsense', false],
]);

it('accepts backed enums as well as text', function (): void {
    expect((new KitTicket)->canMoveStatus(KitTicketStatus::Open, KitTicketStatus::InProgress))->toBeTrue()
        ->and((new KitTicket)->canMoveStatus(KitTicketStatus::Done, KitTicketStatus::Open))->toBeFalse();
});

it('lists the next possible statuses from the current one', function (): void {
    $ticket = (new KitTicket)->forceFill(['status' => 'in_progress']);

    expect($ticket->nextStatuses())->toBe(['done', 'cancelled', 'open'])
        ->and((new KitTicket)->forceFill(['status' => 'done'])->nextStatuses())->toBe([]);
});

it('starts new records in the first status of the map by default', function (): void {
    expect((new KitTicket)->initialStatuses())->toBe(['open']);
});

it('refuses to move the status of a record that was never saved', function (): void {
    (new KitTicket)->forceFill(['status' => 'open'])->transitionTo('in_progress');
})->throws(LogicException::class, 'save the record before moving its status');

it('has a clear message for a status changed by assignment', function (): void {
    expect(StatusChangedOutsideTransition::onUpdate('Booking')->getMessage())
        ->toContain('only through transitionTo()');
});
