<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Documents\PdfNotMade;
use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use App\Modules\Payments\Actions\Papers\RenderPaper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Makes the file of one paper, right after it was written; and every five minutes of all that have none (plan-WP-13 decision 36). While
 * the PDF maker is away the papers wait here and nowhere else: no payment and no page depends on it.
 */
final class RenderPaperJob implements ShouldQueue
{
    use Queueable;

    /** A page takes a second; the slowest one that is still waited for takes core.pdf.total_seconds. */
    private const int BUDGET_SECONDS = 30;

    /** Two in a row without an answer: it is the maker, not the page. */
    private const int AWAY = 2;

    public int $timeout = 55;

    /** @param string|null $paperId null: every paper without a file */
    public function __construct(public readonly ?string $paperId = null)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(RenderPaper $render, MissingPapers $missing): void
    {
        $end = hrtime(true) + self::BUDGET_SECONDS * 1_000_000_000;
        $away = 0;
        foreach ($this->paperId === null ? $missing->files() : [$this->paperId] as $paperId) {
            if ($away >= self::AWAY || hrtime(true) >= $end) {
                return;
            }
            try {
                $render->handle($paperId);
                $away = 0;
            } catch (Throwable $e) {
                // The paper keeps waiting; the next round tries it again.
                report($e);
                $away = $e instanceof PdfNotMade && $e->isAway ? $away + 1 : 0;
            }
        }
    }
}
