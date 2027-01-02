<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use App\Core\Ledger\OwnerBalances;
use Illuminate\Support\Facades\DB;

/**
 * The person-data map (plan-WP-08 decision 31): database/data/person-data-map.php, read, with the checks that keep it
 * whole. The FK sweep reads the live schema (pg_catalog), so a new foreign key to `persons` or `users` that has no row
 * and is not on the actor_reference list shows up in unmappedForeignKeys(), and PersonDataMapTest fails.
 */
final class PersonDataMap
{
    /**
     * Rows of a column whose work package is not built that hold nothing back, as a condition on the table (review W8F2, H1).
     * files: a deleted file is a row without content and stays for ever, and the exports are erased by accounts.requests.
     */
    private const array LET_GO = ['files.owner_person_id' => "deleted_at IS NOT NULL OR bucket = 'exports'"];

    /**
     * Free words in a table where not every row names a person: the columns that find the person they are about, on the same ways as
     * the erasure of these words. A decision without a beneficiary is about a limit of the office.
     */
    private const array FOUND_THROUGH = [
        'payments.hold_note' => ['checkouts.payer_user_id'],
        'refunds.rule_snapshot' => ['checkouts.payer_user_id'],
        // Whoever was asked into a call: by the consult they were asked into, and by the number of their own login.
        'call_invites.phone_hash' => ['consults.person_id', 'users.phone_hash'],
        'call_invites.phone_last3' => ['consults.person_id', 'users.phone_hash'],
        // Through its payment, refund, paper or bank line to the basket, or through the account of a wallet.
        'money_differences.note' => ['checkouts.payer_user_id', OwnerBalances::TABLE.'.owner_id'],
        'money_approvals.reason' => ['money_approvals.beneficiary_user_id'],
        // A line of the bank: through its payment or its refund to the basket, or through wallet money that went out.
        'settlement_rows.resolution_note' => ['checkouts.payer_user_id', 'wallet_payouts.user_id'],
        'booking_interventions.reason' => ['bookings.person_id'],
        'no_show_records.override_reason' => ['bookings.person_id'],
        // About the patient of the consult; and the words of a request are of whoever wrote them.
        'recording_requests.reason_enc' => ['consults.person_id', 'users.phone_hash'],
        'recording_requests.decision_reason' => ['consults.person_id'],
        'quality_reviews.comments_enc' => ['consults.person_id'],
        'service_order_items.name_snapshot' => ['service_orders.person_id'],
    ];

    /**
     * What somebody typed on a public page, in a table without a key to whoever it is about: nobody has proved whose it is, so it can
     * say of no person and of no login that they left something here (AcceptOwnAccountMove asks). PersonDataMapTest holds the table to that.
     *
     * @var list<string>
     */
    public const array TYPED_BY_HAND = [
        'contact_messages.name_enc', 'contact_messages.phone_enc', 'contact_messages.phone_hash', 'contact_messages.email_enc', 'contact_messages.body_enc',
    ];

    /** @var array{rows: array<string, array{subject: string, export: string, erase: string, owner_wp: string, implemented: bool, later?: string}>, actor_reference: list<string>, identifying_columns: list<string>}|null */
    private ?array $data = null;

    public function __construct(private readonly ?string $path = null) {}

    /** @return array<string, array{subject: string, export: string, erase: string, owner_wp: string, implemented: bool, later?: string}> */
    public function rows(): array
    {
        return $this->data()['rows'];
    }

    /** @return array{subject: string, export: string, erase: string, owner_wp: string, implemented: bool, later?: string}|null */
    public function row(string $column): ?array
    {
        return $this->rows()[$column] ?? null;
    }

    /** @return list<string> the columns that together find the person these words are about; none when nobody said so */
    public function foundThrough(string $words): array
    {
        return self::FOUND_THROUGH[$words] ?? [];
    }

    /** @return list<string> */
    public function actorReferences(): array
    {
        return $this->data()['actor_reference'];
    }

    /** @return list<string> */
    public function identifyingColumns(): array
    {
        return $this->data()['identifying_columns'];
    }

    /**
     * Every foreign key to `persons` or `users` in the live schema, as `table.column` (partitions are read through
     * their parent).
     *
     * @return list<string>
     */
    public function foreignKeys(): array
    {
        return array_values(array_map(fn (object $row): string => (string) data_get($row, 'col'), DB::select(<<<'SQL'
            SELECT c.relname || '.' || a.attname AS col
            FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema()
            JOIN pg_class f ON f.oid = k.confrelid
            JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = k.conkey[1]
            WHERE k.contype = 'f' AND f.relname IN ('persons', 'users') AND NOT c.relispartition
            ORDER BY 1
            SQL)));
    }

    /** @return list<string> the foreign keys with no row and no place on the actor_reference list */
    public function unmappedForeignKeys(): array
    {
        $rows = $this->rows();
        $actors = array_flip($this->actorReferences());

        return array_values(array_filter(
            $this->foreignKeys(),
            fn (string $column): bool => ! isset($rows[$column]) && ! isset($actors[$column]),
        ));
    }

    /**
     * What is wrong between the map and the registered sections: an implemented row claimed by no section of its
     * subject or by more than one, and a section that claims a table with no row of its subject.
     *
     * @return list<string>
     */
    public function claimProblems(PersonDataRegistry $registry): array
    {
        $claims = ['person' => [], 'user' => []];
        foreach ($registry->sections() as $section) {
            foreach ($section->tables() as $table) {
                $claims['person'][$table][] = $section->key();
            }
        }
        foreach ($registry->userSections() as $section) {
            foreach ($section->tables() as $table) {
                $claims['user'][$table][] = $section->key();
            }
        }

        $problems = [];
        $mapped = ['person' => [], 'user' => []];
        foreach ($this->rows() as $column => $row) {
            $table = explode('.', $column, 2)[0];
            $mapped[$row['subject']][$table] = true;
            $by = $claims[$row['subject']][$table] ?? [];
            if ($row['implemented'] && count($by) !== 1) {
                $problems[] = "implemented row {$column} is claimed by ".count($by).' sections';
            }
        }
        foreach ($claims as $subject => $tables) {
            foreach ($tables as $table => $keys) {
                if (! isset($mapped[$subject][$table])) {
                    foreach ($keys as $key) {
                        $problems[] = "section {$key} claims {$table}, which has no map row";
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * The tables that hold data of this person and whose row nobody has built an eraser for (`implemented` false), each once,
     * by name. While there is one, a deletion is refused: a module that is not ready never loses or leaks data (plan-WP-08
     * decision 33). A column that no id leads to (a hash, a name) cannot be looked up, so it counts as data.
     *
     * @param  string|null  $userId  the person's own login; null for a dependant
     * @return list<string>
     */
    public function unhandledFor(string $personId, ?string $userId): array
    {
        $open = array_keys(array_filter($this->rows(), fn (array $row): bool => $row['subject'] === 'person' && ! $row['implemented']));
        if ($open === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($open), '?'));
        $types = [];
        foreach (DB::select("SELECT table_name || '.' || column_name AS col, udt_name AS type FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name || '.' || column_name IN ({$marks})", $open) as $row) {
            $types[(string) data_get($row, 'col')] = (string) data_get($row, 'type');
        }

        $ids = $userId === null ? [$personId] : [$personId, $userId];
        $places = implode(',', array_fill(0, count($ids), '?'));
        [$found, $asked, $values] = [[], [], []];
        foreach ($open as $column) {
            [$table, $name] = explode('.', $column, 2);
            if (in_array($column, $this->identifyingColumns(), true) || ($types[$column] ?? null) !== 'uuid') {
                $found[] = $table;
            } else {
                $but = isset(self::LET_GO[$column]) ? ' AND NOT ('.self::LET_GO[$column].')' : '';
                $asked[] = "SELECT '{$table}' AS name WHERE EXISTS (SELECT 1 FROM {$table} WHERE {$name} IN ({$places}){$but})";
                array_push($values, ...$ids);
            }
        }
        if ($asked !== []) {
            foreach (DB::select(implode(' UNION ', $asked), $values) as $row) {
                $found[] = (string) data_get($row, 'name');
            }
        }
        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /** @return list<string> the tables of a person whose row nobody has built an export and an eraser for, by name */
    public function openTables(): array
    {
        $open = array_keys(array_filter($this->rows(), fn (array $row): bool => $row['subject'] === 'person' && ! $row['implemented']));
        $tables = array_values(array_unique(array_map(fn (string $column): string => explode('.', $column, 2)[0], $open)));
        sort($tables);

        return $tables;
    }

    /** @return array{rows: int, implemented: int, left: array<string, int>} rows left per owner work package, in name order */
    public function summary(): array
    {
        $left = [];
        $implemented = 0;
        foreach ($this->rows() as $row) {
            if ($row['implemented']) {
                $implemented++;
            } else {
                $left[$row['owner_wp']] = ($left[$row['owner_wp']] ?? 0) + 1;
            }
        }
        ksort($left);

        return ['rows' => count($this->rows()), 'implemented' => $implemented, 'left' => $left];
    }

    /** @return array{rows: array<string, array{subject: string, export: string, erase: string, owner_wp: string, implemented: bool, later?: string}>, actor_reference: list<string>, identifying_columns: list<string>} */
    private function data(): array
    {
        if ($this->data === null) {
            /** @var array{rows: array<string, array{subject: string, export: string, erase: string, owner_wp: string, implemented: bool, later?: string}>, actor_reference: list<string>, identifying_columns: list<string>} $data */
            $data = require $this->path ?? database_path('data/person-data-map.php');
            $this->data = $data;
        }

        return $this->data;
    }
}
