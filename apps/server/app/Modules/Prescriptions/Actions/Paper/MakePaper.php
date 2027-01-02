<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Paper;

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Documents\PrescriptionPage;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use App\Modules\Prescriptions\Support\WordsSeal;
use App\Modules\Vault\Actions\Items\CreateSystemVaultItem;

/**
 * Makes the file of a signed version, once (plan-WP-17 decision 30): stored encrypted, and from then on that file is the paper. No
 * transaction and no lock is open while the PDF is made. A file that a worker had stored before it died is taken instead of a second one.
 */
final class MakePaper
{
    public function __construct(
        private readonly PrescriptionPage $page,
        private readonly WordsSeal $seal,
        private readonly PdfMaker $maker,
        private readonly FileStore $files,
        private readonly CreateSystemVaultItem $records,
        private readonly Clock $clock,
    ) {}

    /**
     * @return bool true: this call gave the version its file; false: there is one already, or nothing is signed
     *
     * @throws PdfNotMade the paper waits, MakePapersJob tries again
     * @throws BrokenSeal nothing is printed that nobody signed
     */
    public function handle(string $versionId): bool
    {
        $version = PrescriptionVersion::query()->findOrFail($versionId);
        if ($version->signed_at === null || $version->pdf_file_id !== null) {
            return false;
        }
        $prescription = Prescription::query()->findOrFail($version->prescription_id);
        $left = $this->leftBehind($prescription, $version);
        $file = $left ?? $this->make($prescription, $version);
        $isFirst = PrescriptionVersion::query()->whereKey($version->id)->whereNull('pdf_file_id')->toBase()
            ->update(['pdf_file_id' => $file->id, 'updated_at' => $this->clock->now()]) === 1;
        if ($isFirst) {
            $this->records->giveFile($version->id, $file->id);
        }
        // The other worker may have taken the very file this one had just stored.
        if (! $isFirst && PrescriptionVersion::query()->whereKey($version->id)->value('pdf_file_id') !== $file->id) {
            $this->files->delete($file, 'another worker had made this paper already');
        }

        return $isFirst;
    }

    /** Writes down when it was tried, so that a paper that fails each time never stands in front of the others. */
    public function failed(string $versionId): void
    {
        PrescriptionVersion::query()->whereKey($versionId)->whereNull('pdf_file_id')->toBase()->update(['updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }

    private function make(Prescription $prescription, PrescriptionVersion $version): StoredFile
    {
        if (! $this->seal->holds($version)) {
            throw new BrokenSeal($version->id);
        }
        $pdf = $this->maker->make($this->page->of($prescription, $version));

        return $this->files->storeGenerated(ObjectPath::prescription($prescription->id, $version->version_no), $pdf, 'application/pdf',
            "{$prescription->number}-v{$version->version_no}.pdf", $prescription->person_id);
    }

    /** By the person and then by the path: the path begins with the prescription and the number of the version. */
    private function leftBehind(Prescription $prescription, PrescriptionVersion $version): ?StoredFile
    {
        return StoredFile::query()->where('owner_person_id', $prescription->person_id)->where('bucket', Bucket::ClinicalDocs->value)
            ->where('object_key', 'like', "prescriptions/{$prescription->id}/v{$version->version_no}/%")->whereNull('deleted_at')->orderBy('id')->first();
    }
}
