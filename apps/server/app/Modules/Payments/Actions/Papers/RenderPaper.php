<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Papers;

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\PaperPage;

/**
 * Makes the file of a paper, once (plan-WP-13 decision 36): stored encrypted, and from then on that file is the paper. No transaction
 * and no lock is open while the PDF is made; when two workers make one, the first file stays and the other is thrown away.
 */
final class RenderPaper
{
    public function __construct(
        private readonly PaperPage $page,
        private readonly PdfMaker $maker,
        private readonly FileStore $files,
        private readonly MoneyNotices $notices,
        private readonly Clock $clock,
    ) {}

    /**
     * @return bool true: this call made the file; false: there is one already
     *
     * @throws PdfNotMade the paper waits, RenderPaperJob tries again
     */
    public function handle(string $paperId): bool
    {
        $paper = Invoice::query()->findOrFail($paperId);
        if ($paper->pdf_file_id !== null) {
            return false;
        }
        $pdf = $this->maker->make($this->page->of($paper));
        $file = $this->files->storeGenerated(ObjectPath::invoice(), $pdf, 'application/pdf', "{$paper->number}.pdf", $paper->person_id);
        $isFirst = Invoice::query()->whereKey($paper->id)->whereNull('pdf_file_id')->toBase()
            ->update(['pdf_file_id' => $file->id, 'updated_at' => $this->clock->now()]) === 1;
        if (! $isFirst) {
            $this->files->delete($file, 'another worker had made this paper already');

            return false;
        }
        if ($paper->kind === PaperKind::Receipt->value) {
            $this->notices->payer($paper->checkout_id, MoneyNotices::RECEIPT_READY, $paper->id);
        }

        return true;
    }

    /** Writes down when it was tried: the papers that wait for their first try go before it (MissingPapers::files). */
    public function failed(string $paperId): void
    {
        Invoice::query()->whereKey($paperId)->whereNull('pdf_file_id')->toBase()->update(['updated_at' => $this->clock->now()]);
    }
}
