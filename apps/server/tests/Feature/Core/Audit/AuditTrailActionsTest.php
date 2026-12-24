<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditTrailReader;
use App\Core\Database\Partitions;
use App\Core\Http\ListQuery;
use App\Core\Time\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

/*
 * A trail for a reader who may see some actions only (plan-WP-11 R9 (3) and (b), privacy review H4): the list is asked in
 * the SQL, so a page is never short and the cursor never steps over a row.
 */

const WP11KB_TRAIL_SUBJECT = '0194b3a0-0000-7000-8000-0000000000c1';

beforeEach(function (): void {
    $clock = TestClock::install('2027-01-15 06:00:00');
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));
    $subject = PlainSubject::fixture(WP11KB_TRAIL_SUBJECT);
    // Newest first: secret, seen_5, secret, seen_4 ... so every second row is one the reader may not see.
    foreach (range(1, 5) as $step) {
        app(AuditLogger::class)->audit("record.seen_{$step}", $subject, ['version' => $step - 1], ['version' => $step]);
        $clock->advance('1 minute');
        app(AuditLogger::class)->audit('record.secret', $subject, ['version' => $step - 1], ['version' => $step], 'a marker reason');
        $clock->advance('1 minute');
    }
    $this->seen = array_map(fn (int $step): string => "record.seen_{$step}", range(1, 5));
    $this->read = fn (string $query, ?array $actions): array => app(AuditTrailReader::class)
        ->forSubject('plain_subjects', WP11KB_TRAIL_SUBJECT, ListQuery::from(Request::create('/history?'.$query)), $actions)->toArray();
});

it('sends only the actions of the list, in full pages, and loses none', function (): void {
    $found = [];
    $sizes = [];
    $query = 'limit=2';
    do {
        $page = ($this->read)($query, $this->seen);
        $sizes[] = count($page['data']);
        $found = [...$found, ...array_column($page['data'], 'action')];
        $query = 'limit=2&cursor='.urlencode((string) $page['meta']['next_cursor']);
        expect(json_encode($page))->not->toContain('marker');
    } while ($page['meta']['has_more'] && count($sizes) < 9);

    expect($found)->toBe(array_reverse($this->seen))
        ->and($sizes)->toBe([2, 2, 1]);
});

it('shows nothing for an empty list and everything without one', function (): void {
    expect(($this->read)('limit=20', [])['data'])->toBe([])
        ->and(($this->read)('limit=20', null)['data'])->toHaveCount(10);
});

it('takes the list for a loaded model too', function (): void {
    $page = app(AuditTrailReader::class)->forModel(PlainSubject::fixture(WP11KB_TRAIL_SUBJECT), ListQuery::from(Request::create('/history')), ['record.seen_3'])->toArray();

    expect(array_column($page['data'], 'action'))->toBe(['record.seen_3']);
});
