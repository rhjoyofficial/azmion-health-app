<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Core\Documents\PdfNotMade;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Actions\Paper\MakePaper;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Makes the paper of one signed version right after the signature, and every five minutes of all that have none (plan-WP-17 decision 30).
 * While the PDF maker is away the papers wait: the patient reads the words on the page at once.
 */
final class MakePapersJob implements ShouldQueue
{
    use Queueable;

    /** A page takes a second; the slowest one that is still waited for takes core.pdf.total_seconds. */
    private const int BUDGET_SECONDS = 30;

    /** Two in a row without an answer: it is the maker, not the page. */
    private const int AWAY = 2;

    private const int AT_ONCE = 200;

    private const int A_DAY = 86400;

    public int $timeout = 55;

    /** @param  string|null  $versionId  null: every signed version without a file */
    public function __construct(public readonly ?string $versionId = null)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(MakePaper $make, Clock $clock): void
    {
        $end = $clock->now()->addSeconds(self::BUDGET_SECONDS);
        $away = 0;
        foreach ($this->versionId === null ? self::waiting() : [$this->versionId] as $versionId) {
            if ($away >= self::AWAY || $clock->now() >= $end) {
                return;
            }
            try {
                $make->handle($versionId);
                $away = 0;
            } catch (Throwable $fault) {
                $make->failed($versionId);
                $isAway = $fault instanceof PdfNotMade && $fault->isAway;
                self::report($isAway ? 'away' : "wrong.{$versionId}", $fault);
                $away = $isAway ? $away + 1 : 0;
            }
        }
    }

    /** @return list<string> the one whose last try is the longest ago first */
    private static function waiting(): array
    {
        return array_values(PrescriptionVersion::query()->whereNotNull('signed_at')->whereNull('pdf_file_id')
            ->orderBy('updated_at')->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->map(strval(...))->all());
    }

    /** The rounds of every five minutes meet the same trouble again and again: it is written down once a day. */
    private static function report(string $what, Throwable $fault): void
    {
        if (rescue(static fn (): bool => Cache::add("prescriptions.paper_trouble.{$what}", true, self::A_DAY), true)) {
            report($fault);
        }
    }
}
