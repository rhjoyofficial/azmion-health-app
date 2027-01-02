<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\DataRights\HealthRecord\NamedFiles;
use Illuminate\Support\Facades\DB;

/**
 * Which files a row of the database still names (plan-WP-18 decision 9). The sweep, the purge and the erasure ask it before
 * they destroy a file, because ON DELETE RESTRICT protects nothing there: FileStore::delete() keeps the row of the file.
 *
 * It fails closed. Before the first answer it holds its list against the database itself; a reference the list does not
 * know, or one that is gone, stops the caller and turns the health line `file_references` red. So a migration that adds a
 * column with a file in it adds it here too.
 */
final class FilesPointedAt implements NamedFiles
{
    /** Table => columns that hold the id of one file. */
    private const array ONE = [
        'doctor_chat_messages' => ['file_id'],
        'doctor_credential_files' => ['file_id'],
        'doctor_credentials' => ['file_id'],
        'doctors' => ['pending_photo_file_id', 'photo_file_id'],
        'export_jobs' => ['file_id'],
        'health_video_renditions' => ['file_id'],
        'health_video_reviews' => ['source_file_id'],
        'health_video_statements' => ['source_file_id'],
        'health_video_upload_pieces' => ['file_id'],
        'health_videos' => ['caption_file_id', 'cover_file_id', 'film_cover_file_id', 'source_file_id'],
        'invoices' => ['pdf_file_id'],
        'medicine_import_batches' => ['file_id'],
        'phone_change_evidence' => ['file_id'],
        'prescription_versions' => ['pdf_file_id'],
        'recording_replay_files' => ['file_id'],
        'recording_tracks' => ['file_id'],
        'settlement_imports' => ['file_id'],
        'support_messages' => ['file_id'],
        'upload_sessions' => ['original_file_id', 'reduced_file_id'],
        'vault_item_pages' => ['file_id'],
        'vault_items' => ['file_id', 'original_file_id'],
        'voice_notes' => ['file_id'],
    ];

    /**
     * Known, but these hold nothing: the line of a call says that a paper was sent (plan-WP-16 decision 19), and the paper itself is
     * an item of the record. When the record lets the file go, the line stays and says that the paper was removed.
     */
    private const array HOLDS_NOTHING = [
        'call_messages' => ['file_id'],
    ];

    /** Table => columns that hold a list of file ids. No foreign key can guard these. */
    private const array MANY = [
        'insurance_claims' => ['document_file_ids'],
    ];

    /**
     * What the database has: every foreign key to `files`, and every uuid or uuid[] column with the word "file" in its
     * name. A list is marked with [] behind its name.
     */
    private const string IN_DATABASE = <<<'SQL'
        SELECT DISTINCT a.attrelid::regclass::text || '.' || a.attname || CASE WHEN a.atttypid = 'uuid[]'::regtype THEN '[]' ELSE '' END AS reference
        FROM pg_attribute a
        JOIN pg_class t ON t.oid = a.attrelid
        JOIN pg_namespace n ON n.oid = t.relnamespace
        WHERE t.relkind IN ('r', 'p') AND NOT t.relispartition AND a.attnum > 0 AND NOT a.attisdropped
          AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
          AND ((a.atttypid IN ('uuid'::regtype, 'uuid[]'::regtype) AND a.attname ~ '(^|_)files?(_|$)')
               OR EXISTS (SELECT 1 FROM pg_constraint c
                          WHERE c.contype = 'f' AND c.confrelid = 'files'::regclass AND c.conrelid = a.attrelid AND a.attnum = ANY (c.conkey)))
        ORDER BY 1
        SQL;

    /** The comparison is asked once per object: one run of a job, one erasure. */
    private bool $compared = false;

    /**
     * The files among these that some row names.
     *
     * @param  list<string>  $fileIds
     * @param  array<string, list<string>>  $except  table => ids of rows that do not count, because they go together with the file
     * @return list<string>
     *
     * @throws UnknownFileReference
     */
    public function among(array $fileIds, array $except = []): array
    {
        $this->compare();
        if ($fileIds === []) {
            return [];
        }
        $wanted = self::uuids($fileIds);
        $parts = $values = [];
        foreach (self::ONE as $table => $columns) {
            foreach ($columns as $column) {
                $parts[] = "SELECT {$column} AS id FROM {$table} WHERE {$column} = ANY (?::uuid[])";
                $values[] = $wanted;
                // Asked only when there are such rows: a piece of a film has no id of its own.
                if (($except[$table] ?? []) !== []) {
                    $parts[count($parts) - 1] .= ' AND id <> ALL (?::uuid[])';
                    $values[] = self::uuids($except[$table]);
                }
            }
        }
        foreach (self::MANY as $table => $columns) {
            foreach ($columns as $column) {
                $parts[] = "SELECT f.id FROM {$table} t, unnest(t.{$column}) AS f (id) WHERE t.{$column} && ?::uuid[] AND f.id = ANY (?::uuid[]) AND t.id <> ALL (?::uuid[])";
                array_push($values, $wanted, $wanted, self::uuids($except[$table] ?? []));
            }
        }

        return self::column(DB::select(implode(' UNION ', $parts), $values), 'id');
    }

    /** @throws UnknownFileReference */
    public function compare(): void
    {
        if ($this->compared) {
            return;
        }
        $known = [];
        foreach ([...self::ONE, ...self::HOLDS_NOTHING] as $table => $columns) {
            foreach ($columns as $column) {
                $known[] = "{$table}.{$column}";
            }
        }
        foreach (self::MANY as $table => $columns) {
            foreach ($columns as $column) {
                $known[] = "{$table}.{$column}[]";
            }
        }
        $there = self::column(DB::select(self::IN_DATABASE), 'reference');
        $wrong = [
            ...array_map(fn (string $one): string => "{$one} is not in the list", array_values(array_diff($there, $known))),
            ...array_map(fn (string $one): string => "{$one} is gone", array_values(array_diff($known, $there))),
        ];
        if ($wrong !== []) {
            throw new UnknownFileReference('FilesPointedAt does not match the database: '.implode('; ', $wrong));
        }
        $this->compared = true;
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<string>
     */
    private static function column(array $rows, string $name): array
    {
        return array_values(array_filter(array_map(fn (mixed $row): mixed => data_get($row, $name), $rows), is_string(...)));
    }

    /** @param list<string> $ids */
    private static function uuids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
