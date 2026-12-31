<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Http\ListQuery;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\OwnerEntries;
use App\Core\Ledger\OwnerMove;
use App\Core\Time\DhakaTime;
use App\Modules\Perks\Models\TokenLot;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where the tokens of a login came from and went to: the day, a plain word and the number, never the rule, the doctor or the consult
 * (plan-WP-14 decision 8). All invite rewards of a month are one line with the month alone: it names no day and no number of friends.
 */
final readonly class TokenHistory
{
    public function __construct(private OwnerEntries $entries) {}

    /** @return array<string, mixed> data (id, what, tokens, day or month), meta, links */
    public function of(string $userId, ListQuery $list): array
    {
        $months = self::inviteMonths($userId);
        $query = $this->entries->query(TokenPurse::OWNED, $userId);
        $model = $query->getModel();
        $query->where(static fn (Builder $line): Builder => $line->where($model->qualifyColumn('kind'), '<>', EntryKind::InviteReward->value)
            ->orWhereIn($model->getQualifiedKeyName(), array_keys($months)));

        return $list->defaultSort('-id')->cursor($query)->through(OwnerEntries::moveOf(...))
            ->through(static fn (OwnerMove $move): array => self::line($move, $months[$move->id] ?? $move->taka))->toArray();
    }

    /** @return array<string, int> the last entry of each month in Dhaka that paid this login for invites => all of that month */
    private static function inviteMonths(string $userId): array
    {
        $months = [];
        foreach (TokenLot::query()->where('user_id', $userId)->where('source', 'invite')->orderBy('earned_entry_id')->get(['earned_entry_id', 'amount', 'created_at']) as $lot) {
            $month = DhakaTime::toDhaka($lot->created_at)->format('Y-m');
            $months[$month] = [$lot->earned_entry_id, ($months[$month][1] ?? 0) + $lot->amount];
        }

        return array_column($months, 1, 0);
    }

    /** @return array{id: string, what: string, tokens: int, day: string|null, month: string|null} */
    private static function line(OwnerMove $move, int $tokens): array
    {
        $isInvite = $move->kind === EntryKind::InviteReward;

        return ['id' => $move->id, 'what' => self::what($move), 'tokens' => $tokens, 'day' => $isInvite ? null : DhakaTime::date($move->at),
            // Paid in the first days of a month, for the month before.
            'month' => $isInvite ? DhakaTime::toDhaka($move->at)->startOfMonth()->subMonth()->format('Y-m') : null];
    }

    private static function what(OwnerMove $move): string
    {
        return match ($move->kind) {
            EntryKind::TokenEarn => $move->sourceType === 'shop_order' ? 'shop' : 'earned',
            EntryKind::InviteReward => 'invite',
            EntryKind::Refund => 'returned',
            EntryKind::CheckoutSettled => 'spent',
            EntryKind::TokenExpire => 'ended',
            default => 'other',
        };
    }
}
