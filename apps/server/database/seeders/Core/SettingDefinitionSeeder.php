<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use App\Core\Settings\SettingsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The setting definitions the Core kit reads (plan-WP-02 decision 7), copied from spec/08 section 2.
 * The other definitions arrive in WP-05. Upserts by key, so it can run again: definitions follow the spec,
 * values an admin saved (`settings`, `setting_changes`) are never touched. Defaults are SAMPLES (spec/08 status).
 */
final class SettingDefinitionSeeder extends Seeder
{
    private const string EDIT = 'settings.edit';

    public function run(): void
    {
        $rows = array_map(fn (array $row): array => [
            'key' => $row['key'],
            'group' => explode('.', $row['key'])[0],
            'type' => $row['type'],
            'default_value' => json_encode($row['default'], JSON_THROW_ON_ERROR),
            'min_value' => isset($row['min']) ? json_encode($row['min'], JSON_THROW_ON_ERROR) : null,
            'max_value' => isset($row['max']) ? json_encode($row['max'], JSON_THROW_ON_ERROR) : null,
            'allowed' => isset($row['allowed']) ? json_encode($row['allowed'], JSON_THROW_ON_ERROR) : null,
            'scope_types' => '{global}',
            'edit_permission' => self::EDIT,
            'takes_effect' => $row['effect'],
            'is_sensitive' => $row['sensitive'] ?? false,
            'description_en' => $row['description'],
            'updated_at' => DB::raw('now()'),
        ], self::definitions());

        DB::table('setting_definitions')->upsert(
            $rows,
            ['key'],
            ['group', 'type', 'default_value', 'min_value', 'max_value', 'allowed', 'scope_types', 'edit_permission',
                'takes_effect', 'is_sensitive', 'description_en', 'updated_at'],
        );

        app(SettingsService::class)->forget(array_column($rows, 'key'));
    }

    /**
     * spec/08 rows: 2.1 (system.sample_mode, lang.digits; lang.number_grouping is Joy's 12 Dec decision J1), 2.8 (uploads.*, files.url_minutes),
     * 2.10 (api.idempotency_hours), 2.16 (retention.audit_logs.years, retention.access_logs.years). All global, ADM.
     *
     * @return list<array{key: string, type: string, default: mixed, min?: int, max?: int, allowed?: mixed,
     *     effect: string, sensitive?: bool, description: string}>
     */
    public static function definitions(): array
    {
        return [
            [
                'key' => 'system.sample_mode', 'type' => 'bool', 'default' => true, 'effect' => 'now', 'sensitive' => true,
                'description' => 'Sample data and single-person rule publishing are allowed. Off only when every active rule set '
                    .'was reviewed by a second person and no sample doctor is bookable. Change needs step-up.',
            ],
            [
                'key' => 'lang.digits', 'type' => 'enum', 'default' => 'latin', 'allowed' => ['latin', 'bangla'], 'effect' => 'now',
                'description' => 'Digits on screens and documents: Latin or Bangla.',
            ],
            [
                // Not in spec/08 yet: Joy's 12 Dec 2026 decision J1 (plan-WP-03), carried as a spec change.
                'key' => 'lang.number_grouping', 'type' => 'enum', 'default' => 'lakh', 'allowed' => ['lakh', 'international'],
                'effect' => 'now',
                'description' => 'How long numbers are grouped on screens: lakh (12,50,000) or international (1,250,000). Exports never group.',
            ],
            [
                'key' => 'uploads.allowed_types', 'type' => 'text_list',
                // The fixed safe list (what the server can scan) is the allowed set; the default allows all of it.
                'default' => self::SAFE_UPLOAD_TYPES, 'allowed' => self::SAFE_UPLOAD_TYPES, 'min' => 1,
                'effect' => 'now', 'sensitive' => true,
                'description' => 'File types a person may upload, from the list the server can scan.',
            ],
            [
                'key' => 'uploads.max_original_mb', 'type' => 'int', 'default' => 50, 'min' => 1, 'max' => 200, 'effect' => 'now',
                'description' => 'Largest original upload, in MB, before reduction.',
            ],
            [
                'key' => 'uploads.target_kb', 'type' => 'int', 'default' => 1024, 'min' => 100, 'max' => 10240, 'effect' => 'new_records',
                'description' => 'Size an upload is reduced to, in KB. Must stay below the largest original.',
            ],
            [
                'key' => 'files.url_minutes', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 60, 'effect' => 'now', 'sensitive' => true,
                'description' => 'Life of a signed file link, in minutes.',
            ],
            [
                'key' => 'api.idempotency_hours', 'type' => 'int', 'default' => 24, 'min' => 1, 'max' => 168, 'effect' => 'now',
                'description' => 'How long an Idempotency-Key is remembered, in hours.',
            ],
            [
                'key' => 'retention.audit_logs.years', 'type' => 'int', 'default' => 7, 'min' => 5, 'max' => 30, 'effect' => 'now',
                'description' => 'Years the audit log is kept (whole monthly partitions).',
            ],
            [
                'key' => 'retention.access_logs.years', 'type' => 'int', 'default' => 7, 'min' => 5, 'max' => 30, 'effect' => 'now',
                'description' => 'Years the record access log is kept.',
            ],
        ];
    }

    private const array SAFE_UPLOAD_TYPES = [
        'image/jpeg', 'image/png', 'image/heic', 'application/pdf', 'audio/aac', 'audio/ogg', 'audio/mp4',
    ];
}
