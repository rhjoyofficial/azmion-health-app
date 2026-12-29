<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Core\Files\ContentType;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ObjectPath;
use App\Core\Files\ReencodedImage;
use App\Core\Settings\SettingsService;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\OutsideTransaction;
use App\Modules\Vault\Support\RedrawFunnel;
use App\Modules\Vault\Support\StoredPage;
use App\Modules\Vault\Support\UploadLimits;
use App\Modules\Vault\Support\UploadRefused;
use App\Modules\Vault\Support\UploadStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Takes in one picture of an upload (plan-WP-18 decisions 6, 9, 10 and 13): checks it, draws it again from its pixels, makes
 * it small enough and stores it encrypted. The bytes that were sent are never stored.
 *
 * It writes no page row: AddUploadPage does, and deletes the file again when the page was taken meanwhile. Who may upload,
 * and whether the session is open, was asked before. The checks go from cheap to dear: the size of the file, its first
 * bytes, the size its header declares, and only then the pixels.
 */
final class StoreUploadPage
{
    public function __construct(
        private readonly ImageReencoder $reencoder,
        private readonly FileStore $files,
        private readonly SettingsService $settings,
        private readonly RedrawFunnel $funnel,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws UploadRefused */
    public function handle(UploadSession $session, int $pageNo, UploadedFile $picture): StoredPage
    {
        OutsideTransaction::required('StoreUploadPage');

        try {
            $page = $this->redraw($picture, $session->target_bytes);
        } catch (UploadRefused $refused) {
            $this->record($session, $refused);
            throw $refused;
        }

        $file = $this->files->storeGenerated(
            ObjectPath::vaultPage($session->person_id),
            $page->bytes,
            $page->mime,
            // Never the name the file had: "rahim-hiv-report.jpg" is health data nobody needs.
            name: sprintf('page-%02d', $pageNo),
            ownerPersonId: $session->person_id,
            createdBy: $session->user_id,
        );

        return new StoredPage($file, $page->width, $page->height);
    }

    private function redraw(UploadedFile $picture, int $targetBytes): ReencodedImage
    {
        if ((int) $picture->getSize() > $targetBytes) {
            throw UploadRefused::because('page_too_large');
        }

        $bytes = $picture->getContent();
        $types = $this->types();
        // The whole head, not the signature alone: a picture that also says it is a PDF is refused, not cleaned.
        if (! in_array(ContentType::sniff($bytes), $types, true)) {
            throw UploadRefused::because('wrong_type');
        }

        try {
            return $this->funnel->run(fn (): ReencodedImage => $this->fitting($bytes, $types, $targetBytes));
        } catch (FileRefused $refused) {
            throw UploadRefused::because(match ($refused->reason) {
                'image_too_small' => 'image_too_small',
                'image_too_large' => 'page_too_wide',
                'type' => 'wrong_type',
                default => 'image_unreadable',
            });
        }
    }

    /**
     * The picture as large as it came, or in the largest step that fits the target. Every step starts from the bytes that
     * were sent: a picture made smaller twice loses more than one made smaller once. On white: words somebody only made
     * see-through would still be in the file.
     *
     * @param  list<string>  $types
     */
    private function fitting(string $bytes, array $types, int $targetBytes): ReencodedImage
    {
        $page = $this->reencoder->reencode($bytes, new ImageLimits($types, UploadLimits::MIN_SIDE_PX, UploadLimits::MAX_EDGE_PX, onWhite: true));
        $edge = max($page->width, $page->height);

        while (strlen($page->bytes) > $targetBytes) {
            if ($edge <= UploadLimits::MIN_EDGE_PX) {
                throw UploadRefused::because('cannot_reach_target');
            }
            $edge = UploadLimits::nextEdge($edge);
            $page = $this->reencoder->reencode($bytes, new ImageLimits($types, UploadLimits::MIN_SIDE_PX, $edge, downscale: true, onWhite: true));
        }

        return $page;
    }

    /** @return list<string> the types the server can redraw, cut down to what the office still allows */
    private function types(): array
    {
        return array_values(array_intersect(ImageLimits::TYPES, $this->settings->list('uploads.allowed_types')));
    }

    /**
     * The refusal in the audit log, and the end of the upload when the file was not what it must be. One conditional update:
     * of two requests that end it at once, one writes, and a closed upload is not closed again. The files of the other
     * pages wait for the hourly job, which asks first whether they may go.
     */
    private function record(UploadSession $session, UploadRefused $refused): void
    {
        if ($refused->retryAfter !== null) {
            return; // Nothing is wrong with the file: the server is busy.
        }

        DB::transaction(function () use ($session, $refused): void {
            if (! $refused->endsSession) {
                $this->audit->audit('vault.upload.refused', $session, reason: $refused->reason);

                return;
            }

            $ended = UploadSession::query()->whereKey($session->id)
                ->whereIn('status', [UploadStatus::Received->value, UploadStatus::Reduced->value])
                ->update(['status' => UploadStatus::Refused->value, 'refuse_reason' => $refused->reason]);
            if ($ended === 1) {
                $this->audit->audit('vault.upload.refused', $session, after: ['status' => UploadStatus::Refused->value], reason: $refused->reason);
            }
        });
    }
}
