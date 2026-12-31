<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Audit;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * A search of the audit log (plan-WP-24 decision 18). Looking is written down once, with its filter and its reason; its next pages write
 * nothing. The filter stays in the session of the reader under a random id, and only that id stands in the address: a typed id can be
 * the one of a person. The reason is not kept here, it can name an illness.
 *
 * @phpstan-type AuditAsked array{from: string, to: string, actor: string|null, action: string|null, kind: string|null, id: string|null}
 */
final class AuditSearches
{
    private const string SESSION = 'audit_log_searches';

    private const int KEPT = 5;

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock, private readonly SettingsService $settings) {}

    /**
     * @param  AuditAsked  $asked
     * @return string the id of the search
     */
    public function open(User $reader, Session $session, array $asked, #[SensitiveParameter] ?string $reason): string
    {
        // Named so that the log keeps them readable (AuditFieldClassifier).
        $filter = array_filter([
            'since_at' => $asked['from'], 'until_at' => $asked['to'], 'actor_id' => $asked['actor'], 'action' => $asked['action'],
            'subject_type' => $asked['kind'], 'subject_id' => $asked['id'],
        ], is_string(...));
        DB::transaction(fn () => $this->audit->audit('audit_log.searched', $reader, after: $filter, reason: $reason));
        $id = (string) Str::uuid();
        $session->put(self::SESSION, array_slice([...$this->live($reader, $session), $id => [
            'reader' => $reader->id, 'asked' => $asked, 'ends_at' => $this->clock->now()->getTimestamp() + 60 * $this->settings->int('sessions.step_up_minutes'),
        ]], -self::KEPT, preserve_keys: true));

        return $id;
    }

    /** @return AuditAsked|null null: unknown, too old, or somebody else's */
    public function find(User $reader, Session $session, string $id): ?array
    {
        return $this->live($reader, $session)[$id]['asked'] ?? null;
    }

    /** @return array<string, array{reader: string, asked: AuditAsked, ends_at: int}> */
    private function live(User $reader, Session $session): array
    {
        /** @var array<string, array{reader: string, asked: AuditAsked, ends_at: int}> $all */
        $all = (array) $session->get(self::SESSION, []);
        $now = $this->clock->now()->getTimestamp();

        return array_filter($all, static fn (array $one): bool => $one['reader'] === $reader->id && $one['ends_at'] > $now);
    }
}
