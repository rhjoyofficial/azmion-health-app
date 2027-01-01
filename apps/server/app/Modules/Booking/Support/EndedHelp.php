<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Booking\Models\AssistSession;

/** The own sessions of a health worker that are over (AD-66): the day, how it ended and the first letters of the name. The access is gone, so the name is too. */
final readonly class EndedHelp
{
    private const int ROWS = 20;

    public function __construct(private HelpedPeople $people) {}

    /** @return array{rows: list<array{id: string, initials: string|null, startedAt: string, how: string}>, newerUrl: string|null, olderUrl: string|null} */
    public function of(User $worker, mixed $page, string $path): array
    {
        $page = is_string($page) && preg_match('/\A[1-9]\d{0,3}\z/', $page) === 1 ? (int) $page : 1;
        $found = AssistSession::query()->where('health_worker_user_id', $worker->id)->where('status', '<>', 'open')
            ->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * self::ROWS)->limit(self::ROWS + 1)->get();
        $shown = $found->take(self::ROWS)->values();
        $names = $this->people->names(array_values($shown->map(fn (AssistSession $one): string => $one->person_id)->all()));
        $url = fn (int $number): string => PublicUrl::to($path).($number === 1 ? '' : "?page={$number}");

        return [
            'rows' => array_values($shown->map(fn (AssistSession $one): array => [
                'id' => $one->id, 'initials' => isset($names[$one->person_id]) ? self::initials($names[$one->person_id]) : null,
                'startedAt' => $one->created_at->toIso8601ZuluString(), 'how' => (string) $one->closed_by,
            ])->all()),
            'newerUrl' => $page > 1 ? $url($page - 1) : null,
            'olderUrl' => $found->count() > self::ROWS ? $url($page + 1) : null,
        ];
    }

    /** "Rahima Begum" is "R. B." */
    public static function initials(string $name): string
    {
        $words = preg_split('/[\s.]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn (string $word): string => mb_strtoupper((string) grapheme_substr($word, 0, 1)).'.', $words));
    }
}
