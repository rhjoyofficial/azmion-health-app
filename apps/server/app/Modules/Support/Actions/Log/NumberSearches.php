<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Log;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * A search of the message log for one number (plan-WP-15 decision 18). The number becomes its blind index at once; that index and the
 * masked number stay in the session of the staff user under a random id, and only the id stands in the address. The audit log says that
 * somebody searched, not for whom. Two tabs have two ids, so "more" of one never brings rows of the other.
 */
final class NumberSearches
{
    private const string SESSION = 'message_log_searches';

    private const int KEPT = 5;

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock, private readonly SettingsService $settings) {}

    /** @return string the id of the search */
    public function open(User $staff, Session $session, #[SensitiveParameter] string $phone): string
    {
        DB::transaction(fn () => $this->audit->audit('message_log.searched', $staff));
        $id = (string) Str::uuid();
        $session->put(self::SESSION, array_slice([...$this->live($staff, $session), $id => [
            'staff' => $staff->id, 'hash' => bin2hex(BlindIndex::of(BlindIndex::PHONE, $phone)), 'masked' => BdPhone::mask($phone),
            'ends_at' => $this->clock->now()->getTimestamp() + 60 * $this->settings->int('sessions.step_up_minutes'),
        ]], -self::KEPT, preserve_keys: true));

        return $id;
    }

    /** @return array{hash: string, masked: string}|null the raw blind index and the number to show; null: unknown, too old, or somebody else's */
    public function find(User $staff, Session $session, string $id): ?array
    {
        $found = $this->live($staff, $session)[$id] ?? null;

        return $found === null ? null : ['hash' => (string) hex2bin($found['hash']), 'masked' => $found['masked']];
    }

    /** @return array<string, array{staff: string, hash: string, masked: string, ends_at: int}> */
    private function live(User $staff, Session $session): array
    {
        /** @var array<string, array{staff: string, hash: string, masked: string, ends_at: int}> $all */
        $all = (array) $session->get(self::SESSION, []);
        $now = $this->clock->now()->getTimestamp();

        return array_filter($all, static fn (array $one): bool => $one['staff'] === $staff->id && $one['ends_at'] > $now);
    }
}
