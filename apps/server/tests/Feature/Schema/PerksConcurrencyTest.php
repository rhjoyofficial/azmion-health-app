<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use App\Modules\Perks\Models\TokenLot;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\TokenLotFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * M14 races (plan-WP-05 decisions 6 and 7, R1): two writers on the token book and on coupon limits, at READ COMMITTED
 * and REPEATABLE READ. The schedule is the WP-04 one (ConcurrencyTest): the SECOND writer takes its snapshot first;
 * the FIRST writer writes and holds its locks; the second sends its write while the first is open (it must wait);
 * the first commits; the second finishes. The second runs on its own libpq connection, so its statement really waits
 * inside PostgreSQL. Exactly one writer may win; a serialization failure at REPEATABLE READ counts as the loser.
 * The writers send raw SQL, as a buggy or hostile Action would: the database alone must hold.
 * Fixtures are committed through perks_race_a with the factories; every row made is removed at the end by its UUIDv7
 * key, with the triggers off for that cleanup session only. These helpers are perks-prefixed copies of the WP-04 ones
 * (Pest helpers are global functions, one name per suite).
 */

function perksRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.perks_race_a' => config("database.connections.{$default}")]);
    DB::purge('perks_race_a');
    $pdo = DB::connection('perks_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

function perksRaceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.perks_race_a');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('perksRaceAsyncOpen: no connection');
    }

    return $connection;
}

function perksRaceAsyncCollect(Connection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function perksRaceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return perksRaceAsyncCollect($connection);
}

/** @return array{first: ?string, second: ?string, waited: bool} each side's error text (null = committed) */
function perksRaceTwoWriters(PDO $first, string $firstSql, string $secondSql, string $isolation): array
{
    $second = perksRaceAsyncOpen();
    $first->exec("SET lock_timeout = '5s'");
    try {
        perksRaceAsyncRun($second, "SET lock_timeout = '5s'");
        perksRaceAsyncRun($second, "BEGIN ISOLATION LEVEL {$isolation}");
        perksRaceAsyncRun($second, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

        $firstError = null;
        $first->beginTransaction();
        try {
            $first->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            $first->exec($firstSql);
        } catch (PDOException $e) {
            $firstError = $e->getMessage();
            $first->rollBack();
        }

        pg_send_query($second, $secondSql);
        usleep(150_000);
        $waited = pg_connection_busy($second);

        if ($firstError === null) {
            try {
                $first->commit();
            } catch (PDOException $e) {
                $firstError = $e->getMessage();
            }
        }

        $secondError = perksRaceAsyncCollect($second);
        if ($secondError === null) {
            $secondError = perksRaceAsyncRun($second, 'COMMIT');
        } else {
            perksRaceAsyncRun($second, 'ROLLBACK');
        }

        return ['first' => $firstError, 'second' => $secondError, 'waited' => $waited];
    } finally {
        if ($first->inTransaction()) {
            $first->rollBack();
        }
        $first->exec("SET lock_timeout = '0'");
        pg_close($second);
    }
}

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function perksRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('perks_race_a');
    try {
        return DB::connection('perks_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function perksRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $statement = $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid");
        $statement->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM ledger_balances WHERE account_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function perksRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** Exactly one writer committed; the other was refused with one of the expected errors. */
function perksRaceOneWins(array $outcome, array $loserErrors): void
{
    $errors = array_values(array_filter([$outcome['first'], $outcome['second']]));
    expect($errors)->toHaveCount(1);
    expect(collect($loserErrors)->contains(fn (string $text): bool => str_contains($errors[0], $text)))
        ->toBeTrue("unexpected loser error: {$errors[0]}");
}

/**
 * A committed user with a full lot of $amount tokens, and $checkouts open booking checkouts of that user, each with a
 * $taka token discount at 120 tokens per taka (subtotal = discount, so the checkout settles free).
 *
 * @return array{user: string, lot: string, t2000: string, t3000: string, t3100: string, checkouts: list<string>}
 */
function perksRaceTokenUser(int $amount, int $checkouts, int $taka, bool $expired = false, ?string $expiresIn = null): array
{
    return perksRaceCommitted(function () use ($amount, $checkouts, $taka, $expired, $expiresIn): array {
        $expiresAt = match (true) {
            $expiresIn !== null => (string) DB::scalar('SELECT clock_timestamp() + ?::interval', [$expiresIn]),
            $expired => CarbonImmutable::now()->subMinute(),
            default => CarbonImmutable::now()->addYear(),
        };
        $lot = TokenLot::factory()->create(['amount' => $amount, 'expires_at' => $expiresAt]);
        $user = (string) $lot->user_id;
        $person = (string) Person::factory()->create(['user_id' => $user])->getKey();
        $ids = [];
        for ($i = 0; $i < $checkouts; $i++) {
            $ids[] = (string) Checkout::factory()->create(['person_id' => $person, 'payer_user_id' => $user,
                'subtotal_taka' => $taka, 'token_discount_taka' => $taka, 'tokens_per_taka_snapshot' => 120,
                'tokens_spent' => $taka * 120, 'total_taka' => 0])->getKey();
        }

        return ['user' => $user, 'lot' => (string) $lot->id, 'checkouts' => $ids,
            't2000' => TokenLotFactory::account('T2000-user-tokens', $user), 't3000' => TokenLotFactory::account('T3000-tokens-redeemed'),
            't3100' => TokenLotFactory::account('T3100-tokens-expired')];
    });
}

/** A raw token-book entry with one debit and one credit line, as one SQL statement. */
function perksRaceEntrySql(string $kind, string $sourceType, string $sourceId, string $debitAccount, string $creditAccount, int $tokens): string
{
    return "WITH e AS (INSERT INTO journal_entries (book, kind, source_type, source_id, occurred_at)
            VALUES ('reward_tokens', '{$kind}', '{$sourceType}', '{$sourceId}', now()) RETURNING id)
        INSERT INTO journal_lines (entry_id, account_id, debit_amount, credit_amount)
        SELECT e.id, v.account_id, v.debit, v.credit FROM e,
            (VALUES ('{$debitAccount}'::uuid, {$tokens}::bigint, 0::bigint), ('{$creditAccount}'::uuid, 0::bigint, {$tokens}::bigint)) AS v(account_id, debit, credit);";
}

/** A redeem of a free checkout: the lot cut (relative or to an absolute value), the redeem entry, the checkout settled. */
function perksRaceSpendSql(array $ids, string $checkout, int $tokens, ?int $absoluteRemaining = null): string
{
    $cut = $absoluteRemaining === null ? "remaining - {$tokens}" : (string) $absoluteRemaining;

    return "UPDATE token_lots SET remaining = {$cut} WHERE id = '{$ids['lot']}';"
        .perksRaceEntrySql('checkout_settled', 'checkout', $checkout, $ids['t2000'], $ids['t3000'], $tokens)
        ."UPDATE checkouts SET status = 'free' WHERE id = '{$checkout}';";
}

beforeEach(function (): void {
    $this->pdo = perksRacePdo();
    $this->marker = (string) Str::uuid7();
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    perksRaceCleanupSince($this->pdo, $this->marker);
});

it('spends the tokens of one lot once (relative update): no double spend', function (string $isolation): void {
    $ids = perksRaceTokenUser(1000, 2, 5);

    $outcome = perksRaceTwoWriters($this->pdo,
        perksRaceSpendSql($ids, $ids['checkouts'][0], 600),
        perksRaceSpendSql($ids, $ids['checkouts'][1], 600), $isolation);

    perksRaceOneWins($outcome, ['token_lots_remaining_check', 'could not serialize']);
    expect($outcome['waited'])->toBeTrue()
        ->and((int) perksRaceValue($this->pdo, 'SELECT remaining FROM token_lots WHERE id = ?', [$ids['lot']]))->toBe(400)
        ->and((int) perksRaceValue($this->pdo, 'SELECT sum(credit_amount - debit_amount) FROM journal_lines WHERE account_id = ?', [$ids['t2000']]))->toBe(400);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('spends the tokens of one lot once (stale absolute update): the totals refuse the lost update', function (string $isolation): void {
    $ids = perksRaceTokenUser(1000, 2, 5);

    // Both writers read 1,000 and write 400: at READ COMMITTED the second update lands on the first one's 400.
    $outcome = perksRaceTwoWriters($this->pdo,
        perksRaceSpendSql($ids, $ids['checkouts'][0], 600, 400),
        perksRaceSpendSql($ids, $ids['checkouts'][1], 600, 400), $isolation);

    perksRaceOneWins($outcome, ['the lots hold 400 tokens but the T2000 account holds -200', 'could not serialize']);
    expect((int) perksRaceValue($this->pdo, 'SELECT sum(credit_amount - debit_amount) FROM journal_lines WHERE account_id = ?', [$ids['t2000']]))->toBe(400);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('never spends a lot past its expiry, so the expiry takes all of it (both orders, verifier round 1 LOW 3)', function (string $isolation, string $order): void {
    $ids = perksRaceTokenUser(1000, 1, 5, expired: true);
    $spend = perksRaceSpendSql($ids, $ids['checkouts'][0], 600);
    // The expiry job read 1,000 left: it stamps what it finds and posts the 1,000 it read.
    $expire = "UPDATE token_lots SET expired_tokens = remaining, remaining = 0 WHERE id = '{$ids['lot']}';"
        .perksRaceEntrySql('token_expire', 'token_lot', $ids['lot'], $ids['t2000'], $ids['t3100'], 1000);

    $outcome = $order === 'spend first'
        ? perksRaceTwoWriters($this->pdo, $spend, $expire, $isolation)
        : perksRaceTwoWriters($this->pdo, $expire, $spend, $isolation);

    // The spend is always the loser: refused past expiry, or (REPEATABLE READ, expiry first) a serialization failure.
    perksRaceOneWins($outcome, ['is past its expiry', 'expired: it is final', 'could not serialize']);
    expect($order === 'spend first' ? $outcome['first'] : $outcome['second'])->not->toBeNull();
    $lots = (int) perksRaceValue($this->pdo, 'SELECT remaining FROM token_lots WHERE id = ?', [$ids['lot']]);
    $book = (int) perksRaceValue($this->pdo, 'SELECT sum(credit_amount - debit_amount) FROM journal_lines WHERE account_id = ?', [$ids['t2000']]);
    expect($lots)->toBe($book)->and($lots)->toBe(0);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['spend first', 'expiry first']);

it('expires a partly spent lot: a spend before expires_at, then the expiry takes exactly what is left (verifier round 2)', function (): void {
    $ids = perksRaceTokenUser(1000, 1, 5, expiresIn: '1500 milliseconds');
    $this->pdo->beginTransaction();
    $this->pdo->exec(perksRaceSpendSql($ids, $ids['checkouts'][0], 600));
    $this->pdo->commit();
    usleep(1_700_000);

    $this->pdo->beginTransaction();
    $this->pdo->exec("UPDATE token_lots SET expired_tokens = remaining, remaining = 0 WHERE id = '{$ids['lot']}';"
        .perksRaceEntrySql('token_expire', 'token_lot', $ids['lot'], $ids['t2000'], $ids['t3100'], 400));
    $this->pdo->commit();

    expect((int) perksRaceValue($this->pdo, 'SELECT remaining FROM token_lots WHERE id = ?', [$ids['lot']]))->toBe(0)
        ->and((int) perksRaceValue($this->pdo, 'SELECT expired_tokens FROM token_lots WHERE id = ?', [$ids['lot']]))->toBe(400)
        ->and((int) perksRaceValue($this->pdo, 'SELECT sum(credit_amount - debit_amount) FROM journal_lines WHERE account_id = ?', [$ids['t2000']]))->toBe(0);
});

it('lets a spend that began before the expiry time win over the expiry job, whose stale read is refused (LOW 3 boundary)', function (string $isolation): void {
    $ids = perksRaceTokenUser(1000, 1, 5, expiresIn: '1500 milliseconds');
    $this->pdo->exec("SET lock_timeout = '5s'");
    $this->pdo->beginTransaction();
    $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
    // The spend's transaction time is before expires_at, so its cut is allowed; it holds the lot row.
    $this->pdo->exec(perksRaceSpendSql($ids, $ids['checkouts'][0], 600));
    usleep(1_700_000);

    // The expiry job starts after expires_at, read 1,000 left, and stamps what it finds while the spend is open.
    $expiry = perksRaceAsyncOpen();
    try {
        perksRaceAsyncRun($expiry, "SET lock_timeout = '5s'");
        perksRaceAsyncRun($expiry, "BEGIN ISOLATION LEVEL {$isolation}");
        expect(perksRaceAsyncRun($expiry, "SELECT 1 FROM token_lots WHERE id = '{$ids['lot']}' AND expires_at <= now()"))->toBeNull();
        pg_send_query($expiry, "UPDATE token_lots SET expired_tokens = remaining, remaining = 0 WHERE id = '{$ids['lot']}';"
            .perksRaceEntrySql('token_expire', 'token_lot', $ids['lot'], $ids['t2000'], $ids['t3100'], 1000));
        usleep(150_000);
        $waited = pg_connection_busy($expiry);
        $this->pdo->commit();
        $expiryError = perksRaceAsyncCollect($expiry) ?? perksRaceAsyncRun($expiry, 'COMMIT');
        perksRaceAsyncRun($expiry, 'ROLLBACK');
    } finally {
        pg_close($expiry);
        $this->pdo->exec("SET lock_timeout = '0'");
    }

    expect($waited)->toBeTrue()
        ->and(collect(['expired 400 tokens but its token_expire entry takes 1000', 'could not serialize'])
            ->contains(fn (string $text): bool => str_contains((string) $expiryError, $text)))->toBeTrue("expiry error: {$expiryError}");
    $lots = (int) perksRaceValue($this->pdo, 'SELECT remaining FROM token_lots WHERE id = ?', [$ids['lot']]);
    $book = (int) perksRaceValue($this->pdo, 'SELECT sum(credit_amount - debit_amount) FROM journal_lines WHERE account_id = ?', [$ids['t2000']]);
    expect($lots)->toBe($book)->and($lots)->toBe(400);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('never lets a coupon pass max_uses', function (string $isolation): void {
    [$coupon, $first, $second, $users] = perksRaceCommitted(function (): array {
        $coupon = Coupon::factory()->create(['max_uses' => 1, 'max_uses_per_user' => 5]);
        $first = Checkout::factory()->create();
        $second = Checkout::factory()->create();

        return [(string) $coupon->id, (string) $first->id, (string) $second->id, [(string) $first->payer_user_id, (string) $second->payer_user_id]];
    });
    $redeem = fn (string $checkout, string $user): string => "UPDATE checkouts SET coupon_discount_taka = 50, total_taka = 450 WHERE id = '{$checkout}';
        INSERT INTO coupon_redemptions (coupon_id, user_id, checkout_id, discount_taka, redeemed_at)
        VALUES ('{$coupon}', '{$user}', '{$checkout}', 50, now());";

    $outcome = perksRaceTwoWriters($this->pdo, $redeem($first, $users[0]), $redeem($second, $users[1]), $isolation);

    perksRaceOneWins($outcome, ['is used up: 1 live use(s) of at most 1', 'could not serialize']);
    expect($outcome['waited'])->toBeTrue()
        ->and((int) perksRaceValue($this->pdo, 'SELECT count(*) FROM coupon_redemptions WHERE coupon_id = ?', [$coupon]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('never both reverses a coupon use and settles its checkout (both orders, verifier round 2 LOW B)', function (string $isolation, string $order): void {
    [$redemption, $checkout] = perksRaceCommitted(function (): array {
        $coupon = Coupon::factory()->create(['value_taka' => 50, 'max_uses_per_user' => 5]);
        $checkout = Checkout::factory()->create(['subtotal_taka' => 50, 'coupon_discount_taka' => 50, 'total_taka' => 0]);
        $redemption = CouponRedemption::factory()->create(['coupon_id' => $coupon->id, 'checkout_id' => $checkout->id,
            'user_id' => $checkout->payer_user_id, 'discount_taka' => 50]);
        $checkout->update(['status' => 'expired']);

        return [(string) $redemption->id, (string) $checkout->id];
    });
    // The expiry job gives the coupon back; a late settle of the same (free) checkout races it.
    $reverse = "UPDATE coupon_redemptions SET reversed_at = now() WHERE id = '{$redemption}';";
    $settle = "UPDATE checkouts SET status = 'free' WHERE id = '{$checkout}';";

    $outcome = $order === 'reverse first'
        ? perksRaceTwoWriters($this->pdo, $reverse, $settle, $isolation)
        : perksRaceTwoWriters($this->pdo, $settle, $reverse, $isolation);

    perksRaceOneWins($outcome, ['gave back its coupon use', 'is reversed only once its checkout is cancelled or expired', 'could not serialize']);
    $reversed = (int) perksRaceValue($this->pdo, 'SELECT count(*) FROM coupon_redemptions WHERE id = ? AND reversed_at IS NOT NULL', [$redemption]);
    $status = perksRaceValue($this->pdo, 'SELECT status FROM checkouts WHERE id = ?', [$checkout]);
    expect([$reversed, $status])->toBe($order === 'reverse first' ? [1, 'expired'] : [0, 'free']);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['reverse first', 'settle first']);

it('never lets one payer pass max_uses_per_user', function (string $isolation): void {
    [$coupon, $first, $second, $user] = perksRaceCommitted(function (): array {
        $coupon = Coupon::factory()->create(['max_uses' => null, 'max_uses_per_user' => 1]);
        $user = (string) User::factory()->create()->id;
        $person = (string) Person::factory()->create(['user_id' => $user])->getKey();
        $first = Checkout::factory()->create(['person_id' => $person, 'payer_user_id' => $user]);
        $second = Checkout::factory()->create(['person_id' => $person, 'payer_user_id' => $user]);

        return [(string) $coupon->id, (string) $first->id, (string) $second->id, $user];
    });
    $redeem = fn (string $checkout): string => "UPDATE checkouts SET coupon_discount_taka = 50, total_taka = 450 WHERE id = '{$checkout}';
        INSERT INTO coupon_redemptions (coupon_id, user_id, checkout_id, discount_taka, redeemed_at)
        VALUES ('{$coupon}', '{$user}', '{$checkout}', 50, now());";

    $outcome = perksRaceTwoWriters($this->pdo, $redeem($first), $redeem($second), $isolation);

    perksRaceOneWins($outcome, ['already has 1 live use(s) of at most 1 per user', 'could not serialize']);
    expect((int) perksRaceValue($this->pdo, 'SELECT count(*) FROM coupon_redemptions WHERE coupon_id = ?', [$coupon]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

/*
 * Security review of 13 Dec 2026 (plan-WP-05 departure 51): the token release of a checkout's refunds and the
 * re-issue lots of those refunds are capped per checkout, serialised on the checkout row.
 */

/**
 * A committed paid checkout of a user that spent 2,400 tokens (20 taka at 120), redeemed from a lot of 2,400.
 *
 * @return array{user: string, checkout: string, payment: string, t1000: string, t2000: string}
 */
function perksRaceRedeemedCheckout(): array
{
    return perksRaceCommitted(function (): array {
        $lot = TokenLot::factory()->create(['amount' => 2400]);
        $user = (string) $lot->user_id;
        $person = (string) Person::factory()->create(['user_id' => $user])->getKey();
        $checkout = Checkout::factory()->paid()->create(['person_id' => $person, 'payer_user_id' => $user,
            'subtotal_taka' => 500, 'token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => 2400,
            'total_taka' => 480]);
        $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 480]);
        $t2000 = TokenLotFactory::account('T2000-user-tokens', $user);
        app(LedgerPoster::class)->post(Book::RewardTokens, EntryKind::CheckoutSettled, 'checkout', (string) $checkout->id, [
            JournalLine::debit($t2000, 2400),
            JournalLine::credit(TokenLotFactory::account('T3000-tokens-redeemed'), 2400),
        ]);
        $lot->update(['remaining' => 0]);

        return ['user' => $user, 'checkout' => (string) $checkout->id, 'payment' => (string) $payment->id,
            't1000' => TokenLotFactory::account('T1000-tokens-issued'), 't2000' => $t2000];
    });
}

/** A requested refund of 100 taka cash that releases $tokenTaka of the checkout's token discount. */
function perksRaceTokenRefundSql(array $ids, int $tokenTaka): string
{
    return "INSERT INTO refunds (checkout_id, payment_id, amount_taka, cash_taka, wallet_taka, fraction_bp,
        coupon_released_taka, token_released_taka, doctor_clawback_taka, platform_part_taka, destination, reason_code,
        rule_snapshot, status, from_payment_taka, base_taka, to_send_taka, second_person_needed) VALUES ('{$ids['checkout']}', '{$ids['payment']}', 100, 100, 0, 2000, 0, {$tokenTaka}, 0, 0,
        'original_method', 'admin', '{}', 'requested', 100, 100, 0, false);";
}

/** The re-issue of a refund (row 6t): its 'refund' entry (T1000 Dr / T2000 Cr) and the lot, in one statement. */
function perksRaceReissueSql(array $ids, string $refund, int $tokens): string
{
    return "WITH e AS (INSERT INTO journal_entries (book, kind, source_type, source_id, occurred_at)
            VALUES ('reward_tokens', 'refund', 'refund', '{$refund}', now()) RETURNING id),
        l AS (INSERT INTO journal_lines (entry_id, account_id, debit_amount, credit_amount)
            SELECT e.id, v.account_id, v.debit, v.credit FROM e,
                (VALUES ('{$ids['t1000']}'::uuid, {$tokens}::bigint, 0::bigint), ('{$ids['t2000']}'::uuid, 0::bigint, {$tokens}::bigint))
                AS v(account_id, debit, credit))
        INSERT INTO token_lots (user_id, earned_entry_id, source, amount, remaining, expires_at)
        SELECT '{$ids['user']}', e.id, 'refund_reissue', {$tokens}, {$tokens}, now() + interval '1 year' FROM e;";
}

it('never lets the refunds of one checkout release more token discount than it had', function (string $isolation): void {
    $ids = perksRaceRedeemedCheckout();

    $outcome = perksRaceTwoWriters($this->pdo, perksRaceTokenRefundSql($ids, 20), perksRaceTokenRefundSql($ids, 20), $isolation);

    perksRaceOneWins($outcome, ['would release 40 taka of token discount, more than the 20 taka', 'could not serialize']);
    expect($outcome['waited'])->toBeTrue()
        ->and((int) perksRaceValue($this->pdo, 'SELECT sum(token_released_taka) FROM refunds WHERE checkout_id = ?', [$ids['checkout']]))->toBe(20);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('never lets two refunds of one checkout re-issue more tokens than it spent', function (string $isolation): void {
    $ids = perksRaceRedeemedCheckout();
    // Two succeeded refunds that each released the whole 20 taka: written with the triggers off (the release cap
    // above refuses this state), so the re-issue cap is raced on its own.
    [$first, $second] = perksRaceCommitted(function () use ($ids): array {
        DB::connection('perks_race_a')->statement('SET session_replication_role = replica');
        try {
            $make = fn (): string => (string) Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $ids['checkout'],
                'payment_id' => $ids['payment'], 'token_released_taka' => 20, 'completed_at' => CarbonImmutable::now()])->getKey();

            return [$make(), $make()];
        } finally {
            DB::connection('perks_race_a')->statement('SET session_replication_role = DEFAULT');
        }
    });

    $outcome = perksRaceTwoWriters($this->pdo, perksRaceReissueSql($ids, $first, 2400), perksRaceReissueSql($ids, $second, 2400), $isolation);

    perksRaceOneWins($outcome, ['would re-issue 4800 tokens, more than the 2400 tokens it spent', 'could not serialize']);
    expect((int) perksRaceValue($this->pdo, "SELECT sum(amount) FROM token_lots WHERE user_id = ? AND source = 'refund_reissue'", [$ids['user']]))->toBe(2400);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
