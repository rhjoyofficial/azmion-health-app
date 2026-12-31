<?php

declare(strict_types=1);

namespace App\Modules\Payments\Reports;

use App\Core\Ledger\Book;
use App\Core\Ledger\BookBalances;
use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\HidesSmall;
use App\Core\Reports\MonthTable;
use App\Core\Reports\Names;
use App\Core\Reports\Numbers;
use App\Core\Reports\Part;
use App\Core\Reports\Report;
use App\Core\Reports\SaysNow;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Contracts\MoneyFigures;

/**
 * The money of a time by day and speciality, from the books (plan-WP-24 decisions 3 and 6). Each row holds by itself: paid + owed = given
 * back + doctors + partners + ours.
 */
final readonly class MoneyReport implements Report, SaysNow
{
    private const array ROWS = ['FIN', 'ADM'];

    private const array SUMS = ['APR'];

    /** Column => the sum of MoneySums. */
    private const array MONEY = ['paid' => 'paidTaka', 'owed' => 'owedTaka', 'back' => 'backTaka', 'doctors' => 'doctorsTaka', 'partners' => 'partnersTaka', 'ours' => 'oursTaka'];

    /** Beside them, in no sum of theirs: it belongs to no booking. */
    private const array BESIDE = ['fees' => 'feesTaka', 'paid_out' => 'paidOutTaka'];

    public function __construct(
        private PermissionSet $permissions,
        private MoneyFigures $books,
        private Numbers $numbers,
        private HidesSmall $small,
        private BookBalances $balances,
    ) {}

    public function key(): string
    {
        return 'money';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), self::ROWS, self::SUMS);
    }

    public function narrows(Sight $sight): array
    {
        return [Part::Field->value => Names::fields()];
    }

    public function columns(Sight $sight): array
    {
        return [$sight === Sight::Rows ? new Column('day', Unit::Day) : new Column('month', Unit::Month), new Column('field'),
            ...array_map(static fn (string $key): Column => new Column($key, Unit::Taka, adds: true), array_keys(self::moneyOf($sight)))];
    }

    public function rows(Ask $ask): iterable
    {
        if ($ask->sight === Sight::Sums) {
            yield from $this->table($ask)->rows();

            return;
        }
        $fields = Names::fields();
        foreach ($this->books->byField($ask->span) as ['day' => $day, 'field' => $field, 'sums' => $sums]) {
            $money = array_map(static fn (string $sum): int => $sums->{$sum}, self::moneyOf($ask->sight));
            if (($ask->only['field'] ?? $field) === $field && array_filter($money) !== []) {
                yield ['day' => $day, 'field' => $fields[$field] ?? Words::get('reports.none'), ...$money];
            }
        }
    }

    public function sums(Ask $ask): array
    {
        if ($ask->sight === Sight::Sums) {
            return $this->table($ask)->sums(array_keys(self::MONEY));
        }
        $money = self::moneyOf($ask->sight);
        if ($ask->only === []) {
            $sums = $this->books->of($ask->span);

            return array_map(static fn (string $sum): int => $sums->{$sum}, $money);
        }

        return array_combine(array_keys($money), array_map(fn (string $key): int => $this->numbers->get("money_{$key}")->of($ask->span, [], $ask->only)[0]->value, array_keys($money)));
    }

    public function now(Sight $sight): array
    {
        if ($sight === Sight::Sums) {
            return [];
        }
        $open = $this->books->open();
        $taka = static fn (string $key): array => ['unit' => Unit::Taka, 'value' => $open[$key]];

        return ['dues' => $taka('duesTaka'), 'wallets' => $taka('walletsTaka'), 'to_send_back' => $taka('toSendBackTaka'), 'to_doctors' => $taka('doctorsTaka'),
            'to_partners' => $taka('partnersTaka'), 'tokens' => ['unit' => Unit::Count, 'value' => $this->balances->outstanding(Book::RewardTokens)]];
    }

    private function table(Ask $ask): MonthTable
    {
        $done = MonthTable::of($this->numbers->get('consults_done')->of($ask->span, [Part::Month, Part::Field]), Part::Field);
        $cells = $hasMoney = [];
        foreach ($this->books->byField($ask->span) as ['day' => $day, 'field' => $field, 'sums' => $sums]) {
            [$month, $group] = [substr($day, 0, 7), (string) $field];
            foreach (self::MONEY as $key => $sum) {
                $cells[$key][$month][$group] = $sums->{$sum} + ($cells[$key][$month][$group] ?? 0);
                $hasMoney[$month][$group] = ($hasMoney[$month][$group] ?? false) || $sums->{$sum} !== 0;
            }
        }
        // One rule for the whole row: what is hidden of one kind of money could be worked out from the others.
        $hidden = $this->small->inEachMonth($done, $hasMoney);

        $table = new MonthTable('field', [...Names::fields(), '' => Words::get('reports.none')], $ask->only['field'] ?? null);
        foreach (array_keys(self::MONEY) as $key) {
            $table->column($key, $cells[$key] ?? [], $hidden);
        }

        return $table;
    }

    /** @return array<string, string> */
    private static function moneyOf(Sight $sight): array
    {
        return $sight === Sight::Rows ? [...self::MONEY, ...self::BESIDE] : self::MONEY;
    }
}
