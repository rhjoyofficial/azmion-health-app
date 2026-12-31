<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Calls\Contracts\OwnConsults;
use Illuminate\Support\Facades\DB;

/** The medical leads who work now, and which of them judges a consult: the one with the fewest open reviews, never one of its own sides. */
final class MedicalLeads
{
    public function __construct(private readonly OwnConsults $own) {}

    /** @return array<string, User> */
    public static function all(): array
    {
        return User::query()->where('status', 'active')->whereIn('id', DB::table('user_roles as h')->join('roles as r', 'r.id', '=', 'h.role_id')->where('r.code', 'ML')->whereNull('h.revoked_at')->select('h.user_id'))
            ->orderBy('id')->get()->keyBy('id')->all();
    }

    /** @return array<string, int> open reviews by lead */
    public static function open(): array
    {
        return QualityReview::query()->where('status', 'assigned')->whereNotNull('reviewer_id')->selectRaw('reviewer_id, count(*) AS open')->groupBy('reviewer_id')
            ->pluck('open', 'reviewer_id')->map(static fn (mixed $open): int => (int) $open)->all();
    }

    /**
     * @param  array<string, User>  $leads
     * @param  array<string, int>  $open
     */
    public function nextFor(string $consultId, array $leads, array $open): ?string
    {
        $ids = array_keys($leads);
        usort($ids, static fn (string $a, string $b): int => [$open[$a] ?? 0, $a] <=> [$open[$b] ?? 0, $b]);

        return array_find($ids, fn (string $id): bool => ! $this->own->isOwn($leads[$id], $consultId));
    }
}
