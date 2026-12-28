<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Answers with the file of a paper. Not mine, unknown and not made yet are the same 404. */
final class PaperFile
{
    public function __construct(private readonly FileStore $files) {}

    /** A paper of a basket that this login paid; nobody of the family has it, not even the patient. */
    public function toPayer(User $payer, string $paperId): Response
    {
        return $this->answer(Invoice::query()->whereKey($paperId)
            ->whereIn('checkout_id', Checkout::query()->select('id')->where('payer_user_id', $payer->id))->first());
    }

    /** Any paper. The route has asked for the right of finance. */
    public function toFinance(string $paperId): Response
    {
        return $this->answer(Invoice::query()->find($paperId));
    }

    private function answer(?Invoice $paper): Response
    {
        $file = $paper?->pdf_file_id === null ? null : StoredFile::query()->whereNull('deleted_at')->find($paper->pdf_file_id);
        if ($paper === null || $file === null) {
            throw new NotFoundHttpException;
        }

        // Read to its end before the first byte leaves: a damaged file is an error, never half a paper.
        return new Response($this->files->read($file), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename={$paper->number}.pdf",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}
