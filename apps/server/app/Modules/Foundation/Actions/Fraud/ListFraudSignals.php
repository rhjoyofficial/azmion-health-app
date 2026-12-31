<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions\Fraud;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Fraud\FraudAccess;
use App\Modules\Foundation\Models\FraudSignal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** AD-24, the list of misuse (plan-WP-25): what is open, or what was decided. Counts only; names stand on the page of one line. */
final readonly class ListFraudSignals
{
    private const array STATUSES = ['open', 'dismissed', 'confirmed'];

    public function __construct(private FraudAccess $access) {}

    /** @return array<string, mixed> FraudPage */
    public function handle(Request $request, User $staff): array
    {
        $signals = $this->access->signals($staff);
        if ($signals === []) {
            throw new NotFoundHttpException;
        }
        $isAsked = is_array($request->query('filter')) && array_key_exists('status', $request->query('filter'));
        /** @var Paginated<array<string, mixed>> $rows */
        $rows = ListQuery::from($request)->defaultSort('-created_at')->filters([
            'status' => fn (Builder $query, string $status): Builder => $query->where('status', self::one($status, self::STATUSES, 'status')),
            'signal' => fn (Builder $query, string $signal): Builder => $query->where('signal', self::one($signal, $signals, 'signal')),
        ])->cursor(FraudSignal::query()->whereIn('signal', $signals)->when(! $isAsked, static fn (Builder $query) => $query->where('status', 'open')))
            ->through(self::row(...));

        return ['rows' => $rows->toArray(), 'signals' => $signals];
    }

    /** @return array<string, mixed> FraudRow */
    public static function row(FraudSignal $line): array
    {
        $kind = $line->details['kind'] ?? $line->details['of'] ?? null;

        return [
            'id' => $line->id,
            'signal' => $line->signal,
            'kind' => is_string($kind) ? $kind : null,
            'status' => $line->status,
            'amount' => $line->amount,
            'times' => $line->times,
            'firstAt' => DhakaTime::toDhaka($line->created_at)->toIso8601String(),
            'lastAt' => DhakaTime::toDhaka($line->last_at)->toIso8601String(),
            'url' => "/admin/fraud/{$line->id}",
        ];
    }

    /** @param  list<string>  $of */
    private static function one(string $value, array $of, string $name): string
    {
        return in_array($value, $of, true) ? $value : throw InvalidListQuery::filter($name, 'Send one of: '.implode(', ', $of).'.');
    }
}
