<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Audit\AuditRowHash;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Rows of the audit log as AuditLogger leaves them, and the page that searches them (WP-24b). */
final class AuditLogFixtures
{
    public const string PAGE = '/admin/audit';

    /**
     * One row, a minute ago when nothing else is said. The values stand in `$with['after']` as the logger stores them: open or as a hash.
     *
     * @param  array{by?: string|null, role?: string|null, for?: string|null, before?: array<string, mixed>, after?: array<string, mixed>, reason?: string|null, at?: string}  $with
     */
    public static function row(string $action, string $type, string $id, array $with = []): string
    {
        $at = $with['at'] ?? AuditRowHash::time(app(Clock::class)->now()->subMinute());
        $row = (string) Str::uuid7();
        DB::insert("INSERT INTO audit_logs (id, occurred_at, actor_user_id, actor_role, acting_for_person_id, action, subject_type, subject_id, before, after, reason, row_hash)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, decode('00', 'hex'))", [
            $row, $at, $with['by'] ?? null, $with['role'] ?? null, $with['for'] ?? null, $action, $type, $id,
            isset($with['before']) ? json_encode($with['before'], JSON_THROW_ON_ERROR) : null,
            isset($with['after']) ? json_encode($with['after'], JSON_THROW_ON_ERROR) : null, $with['reason'] ?? null,
        ]);

        return $row;
    }

    /** @param  array<string, string>  $asked */
    public static function ask(array $asked = []): TestResponse
    {
        return OfficeFixtures::post(self::PAGE.'/search', ['from' => '2027-01-01', 'to' => '2027-01-31', ...$asked], self::PAGE);
    }

    /**
     * What the page shows for a search, as the signed in reader gets it.
     *
     * @param  array<string, string>  $asked
     * @return array<string, mixed>
     */
    public static function search(array $asked = []): array
    {
        return self::props((string) self::ask($asked)->assertSessionHasNoErrors()->assertRedirect()->headers->get('Location'));
    }

    /** @return array<string, mixed> */
    public static function props(string $url): array
    {
        return json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true)['props'];
    }

    /** @param  array<string, string>  $asked @return list<string> the actions of the rows, in their order */
    public static function actions(array $asked = []): array
    {
        return array_column(self::search($asked)['rows']['data'], 'action');
    }

    /** Another login of the same human: what counts is the number of the phone. */
    public static function samePhone(User $staff, User $patient): void
    {
        $staff->forceFill(['phone_enc' => $patient->phone_enc, 'phone_hash' => $patient->phone_hash])->save();
    }
}
