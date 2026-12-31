<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Core\Sheets\SheetWriter;
use App\Modules\Admin\Support\OnlyReports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * A report of the staff as a file (plan-WP-24 decision 11): the rows of `export_jobs` with kind `admin_report`, and no others. The copies of
 * the own data that patients ask for stand in the same table and belong to Accounts.
 *
 * `params` holds what was asked and never a person: report, sight, from, to, only, locale.
 *
 * @property string $id
 * @property string $requested_by
 * @property string $kind
 * @property array{report: string, sight: string, from: string, to: string, only: array<string, string>, locale: string} $params
 * @property key-of<SheetWriter::MIME> $format
 * @property string $status
 * @property string|null $file_id
 * @property int|null $row_count
 * @property int $download_count
 * @property string|null $failed_reason
 * @property CarbonImmutable|null $as_of
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[ScopedBy(OnlyReports::class)]
final class ReportExport extends Model
{
    use ModuleRecord;

    public const string KIND = 'admin_report';

    public const array WAITING = ['queued', 'running'];

    protected $table = 'export_jobs';

    protected $guarded = [];

    protected $attributes = ['kind' => self::KIND];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'params_hash' => Bytea::class,
            'row_count' => 'integer',
            'download_count' => 'integer',
            'as_of' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
