<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The pictures a doctor may open, on the console and in the doctor app: one rule for both. Never an original PDF (CR-30). */
final class DoctorFiles
{
    public function __construct(private readonly ItemPages $pages) {}

    public function serve(Request $request, User $doctor, string $fileId): StreamedResponse
    {
        return $this->pages->serve($request, $fileId, function (VaultItem $item, bool $isOriginal) use ($doctor): void {
            if ($isOriginal) {
                throw new NotFoundHttpException;
            }
            Gate::forUser($doctor)->authorize('viewAsDoctor', $item);
        });
    }
}
