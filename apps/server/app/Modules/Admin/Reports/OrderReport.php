<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Jobs\MakeReportFileJob;
use App\Modules\Admin\Models\ReportExport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Somebody orders a report as a file (plan-WP-24 decision 11). The same order while the first one is still being made gives the first one:
 * the database keeps the two apart (export_jobs_one_report_unique).
 */
final readonly class OrderReport
{
    public const array FORMATS = ['csv', 'xlsx'];

    public function __construct(private Question $question, private AuditLogger $audit, private Clock $clock) {}

    /** @param  array<array-key, mixed>  $asked  from, to and only[...] */
    public function handle(User $user, string $key, array $asked, string $format): ReportExport
    {
        [$report, $ask] = $this->question->of($user, $key, $asked);
        if (! in_array($format, self::FORMATS, true)) {
            throw ValidationException::withMessages(['format' => [Words::get('reports.wrong.format')]])->redirectTo("/admin/reports/{$key}");
        }
        $only = $ask->only;
        ksort($only);
        $params = ['report' => $report->key(), 'sight' => $ask->sight->value, 'from' => $ask->span->from, 'to' => $ask->span->to, 'only' => $only, 'locale' => app()->getLocale()];
        $hash = hash('sha256', json_encode([$params, $format], JSON_THROW_ON_ERROR), true);

        return DB::transaction(function () use ($user, $params, $format, $hash): ReportExport {
            // Two presses at once wait here for each other, so the second one finds the first.
            DB::statement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["report:{$user->id}"]);
            $running = ReportExport::query()->where('requested_by', $user->id)->whereIn('status', ReportExport::WAITING)->whereRaw("params_hash = decode(?, 'hex')", [bin2hex($hash)])->first();
            if ($running !== null) {
                return $running;
            }
            $export = ReportExport::query()->create([
                'requested_by' => $user->id, 'params' => $params, 'params_hash' => $hash, 'format' => $format, 'status' => 'queued', 'created_at' => $this->clock->now(),
            ]);
            $this->audit->audit('report.ordered', $export, reason: self::about($export));
            MakeReportFileJob::dispatch($export->id)->afterCommit();

            return $export;
        });
    }

    /** What the audit says of a file: which report, which days, which form. It names nobody. */
    public static function about(ReportExport $export): string
    {
        return "{$export->params['report']} {$export->params['from']} {$export->params['to']} {$export->format}";
    }
}
