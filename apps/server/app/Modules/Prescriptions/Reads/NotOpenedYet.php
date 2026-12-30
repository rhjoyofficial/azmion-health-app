<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Notify\Sms\LogOnlySmsGateway;
use App\Core\Notify\Sms\NoSmsGateway;
use App\Core\Notify\Sms\PracticeSmsGateway;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\WhoToCall;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Whom our people call because something important on a prescription was not opened (plan-WP-17 decisions 17 and 26): a change, a cancel, or
 * a serious note about a private medicine. One row for each person, with since when and whom to call, and nothing that says which of the
 * three it is, nor of which prescription: whoever reads this list must not learn that somebody keeps a medicine private.
 *
 * As long as no SMS leaves the house it stands here at once; then after `rx.changed_unread_minutes`. The caller asks the right and writes
 * the access log of the numbers it shows.
 */
final readonly class NotOpenedYet
{
    private const string OPEN = <<<'SQL'
        SELECT p.person_id, w.told_at AS since
          FROM prescription_change_watch w JOIN prescription_versions v ON v.id = w.version_id JOIN prescriptions p ON p.id = v.prescription_id
         WHERE w.opened_at IS NULL AND v.status = CASE w.what WHEN 'cancelled' THEN 'cancelled' ELSE 'signed' END
        UNION ALL
        SELECT p.person_id, n.created_at
          FROM prescription_private_conflicts n JOIN prescription_items i ON i.id = n.item_id
          JOIN prescription_versions v ON v.id = i.version_id JOIN prescriptions p ON p.id = v.prescription_id
         WHERE n.serious AND n.read_at IS NULL AND v.status = 'signed'
        SQL;

    public function __construct(private SettingsService $settings, private SmsGateway $sms, private WhoToCall $who, private Clock $clock) {}

    /** @return LengthAwarePaginator<int, array{personId: string, since: string, call: array{phone: string, of: string, name: string|null}|null}> who waits longest first */
    public function page(int $page = 1, int $perPage = 20): LengthAwarePaginator
    {
        $before = $this->clock->now()->subMinutes($this->isSmsLive() ? $this->settings->int('rx.changed_unread_minutes') : 0)->format('Y-m-d H:i:s.uP');
        /** @var LengthAwarePaginator<int, object{person_id: string, since: string}&stdClass> $rows */
        $rows = DB::query()->fromRaw('('.self::OPEN.') AS waiting')->whereRaw('since <= ?::timestamptz', [$before])->groupBy('person_id')
            ->selectRaw('person_id, to_char(min(since) AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS since')
            ->orderByRaw('min(since), person_id')->paginate($perPage, page: $page);
        $ids = array_map(static fn (stdClass $row): string => (string) $row->person_id, $rows->items());
        // Nobody has booked here: whoever has no number of their own or of the family has no number at all.
        $nobody = strtolower((string) Str::uuid7());
        $calls = $ids === [] ? [] : $this->who->of(array_combine($ids, array_map(static fn (string $id): array => ['person' => $id, 'booker' => $nobody, 'consult' => null], $ids)));

        return $rows->through(static function (stdClass $row) use ($calls): array {
            $call = $calls[(string) $row->person_id] ?? null;

            return ['personId' => (string) $row->person_id, 'since' => (string) $row->since, 'call' => $call === null ? null : ['phone' => $call['phone'], 'of' => $call['of']->value, 'name' => $call['name']]];
        });
    }

    private function isSmsLive(): bool
    {
        return ! in_array($this->sms->name(), [NoSmsGateway::NAME, LogOnlySmsGateway::NAME, PracticeSmsGateway::NAME], true);
    }
}
