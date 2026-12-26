<?php

declare(strict_types=1);

use App\Modules\Vault\Actions\Timeline\RemoveTimelineEntry;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/* plan-WP-18 decision 23: one writer of the timeline for every module, one entry for one record. */

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
    [, $this->person] = PeopleFixtures::patient();
    $this->ref = (string) Str::uuid7();
    $this->write = fn (string $title, string $at, TimelineRef $type = TimelineRef::VaultItem, ?string $personId = null) => app(WriteTimelineEntry::class)
        ->handle($personId ?? $this->person->id, 'report', $type, $this->ref, CarbonImmutable::parse($at), $title);
});

it('writes one entry for a record, with the moment to the microsecond', function (): void {
    ($this->write)('Blood test', '2027-01-10 00:00:00.123456+06:00');

    $entry = TimelineEntry::query()->sole();
    expect($entry->only(['person_id', 'kind', 'ref_type', 'ref_id', 'title']))->toBe([
        'person_id' => $this->person->id, 'kind' => 'report', 'ref_type' => 'vault_item', 'ref_id' => $this->ref, 'title' => 'Blood test',
    ])->and(DB::scalar("SELECT to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM timeline_entries"))->toBe('2027-01-09 18:00:00.123456')
        ->and($entry->created_at->equalTo($this->clock->now()))->toBeTrue();
});

it('changes the entry when the record is written again', function (): void {
    ($this->write)('Blood test', '2027-01-10 00:00+06:00');
    $id = TimelineEntry::query()->value('id');
    $begun = $this->clock->now();
    $this->clock->advance('1 hour');
    ($this->write)('Blood test of January', '2027-01-11 00:00+06:00');

    $entry = TimelineEntry::query()->sole();
    expect($entry->id)->toBe($id)
        ->and($entry->title)->toBe('Blood test of January')
        ->and($entry->occurred_at->equalTo(CarbonImmutable::parse('2027-01-11 00:00+06:00')))->toBeTrue()
        ->and($entry->created_at->equalTo($begun))->toBeTrue()
        ->and($entry->updated_at->equalTo($this->clock->now()))->toBeTrue();
});

it('never moves an entry to another person', function (): void {
    ($this->write)('Blood test', '2027-01-10 00:00+06:00');
    [, $other] = PeopleFixtures::patient('Kamal Hossain');

    expect(fn () => ($this->write)('Blood test', '2027-01-10 00:00+06:00', personId: $other->id))->toThrow(LogicException::class)
        ->and(TimelineEntry::query()->sole()->person_id)->toBe($this->person->id);
});

it('takes away the entry of this record only, and is content when there is none', function (): void {
    ($this->write)('Blood test', '2027-01-10 00:00+06:00');
    ($this->write)('Consult', '2027-01-10 00:00+06:00', TimelineRef::Consult);

    app(RemoveTimelineEntry::class)->handle(TimelineRef::VaultItem, $this->ref);
    app(RemoveTimelineEntry::class)->handle(TimelineRef::VaultItem, $this->ref);

    expect(TimelineEntry::query()->pluck('ref_type')->all())->toBe(['consult']);
});
