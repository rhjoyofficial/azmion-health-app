<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Paper;

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Documents\PaperMark;
use App\Modules\Prescriptions\Documents\PrescriptionPage;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use App\Modules\Prescriptions\Support\WordsSeal;

/**
 * The paper somebody asks for now (plan-WP-17 decisions 30 and 31). One that counts is the file that was made once. One that was replaced or
 * cancelled is printed again from the signed words with a thick frame that says so, and so is one whose file is lost, with the day of the
 * print. Such a print is handed out and never stored. Who may have it is asked by the caller.
 */
final readonly class PaperToHand
{
    public function __construct(
        private PrescriptionPage $page,
        private WordsSeal $seal,
        private PdfMaker $maker,
        private FileStore $files,
        private Clock $clock,
    ) {}

    /**
     * @return string|null null: the paper is still being made
     *
     * @throws PdfNotMade a paper that does not count is never handed out without its frame
     * @throws BrokenSeal
     */
    public function handle(Prescription $prescription, PrescriptionVersion $version): ?string
    {
        if ($version->signed_at === null || $version->pdf_file_id === null) {
            return null;
        }
        $endedAt = $version->endedAt();
        $stored = $endedAt === null ? $this->stored($version->pdf_file_id) : null;
        if ($stored !== null) {
            return $stored;
        }
        if (! $this->seal->holds($version)) {
            throw new BrokenSeal($version->id);
        }
        $frame = $endedAt === null ? [] : [$version->status === 'cancelled' ? PaperMark::cancelled($endedAt) : PaperMark::replaced($endedAt)];

        return $this->maker->make($this->page->of($prescription, $version, [...$frame, PaperMark::printedAgain($this->clock->now())]));
    }

    /** A lost or damaged file is trouble for people of ours, and no reason to leave the patient without the paper. */
    private function stored(string $fileId): ?string
    {
        $file = StoredFile::query()->whereNull('deleted_at')->find($fileId);
        if ($file === null) {
            return null;
        }
        try {
            return $this->files->read($file);
        } catch (FileUnavailable $lost) {
            report($lost);

            return null;
        }
    }
}
