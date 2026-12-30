<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Papers;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Vault\Support\ItemPages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The picture of a paper behind its signed link (plan-WP-16 decision 19). The link alone opens nothing: who asks must still belong to
 * the consult and still see the paper, and each opening stands in the access log before a byte of it goes.
 */
final class OpenPaper
{
    public function __construct(
        private readonly ItemPages $pages,
        private readonly MayEnter $mayEnter,
        private readonly ReadPapers $papers,
        private readonly PersonGuard $people,
        private readonly AccessLogger $access,
    ) {}

    public function handle(Request $request, User $reader, string $fileId, bool $isDoctorsDoor): StreamedResponse
    {
        $fileId = strtolower($fileId);

        return $this->pages->serve($request, $fileId, function (Model $item, bool $isOriginal) use ($reader, $fileId, $isDoctorsDoor): void {
            $consult = $isOriginal ? null : Consult::query()->whereKey($item->getAttribute('consult_id'))->first();
            $role = $consult === null ? null : $this->mayEnter->role($reader, $consult);
            if ($consult === null || $role === null || ($role === CallRole::Doctor) !== $isDoctorsDoor
                || ($this->papers->handle($reader, $consult, $role, $fileId)[0]->item ?? null)?->id !== $item->getKey()) {
                throw new NotFoundHttpException;
            }
            $this->access->log($consult->person_id, $item, $this->basis($reader, $consult->person_id, $role));
        });
    }

    /** Also puts the role somebody of the patient's side reads as into the audit context. */
    private function basis(User $reader, string $personId, CallRole $role): AccessBasis
    {
        return match ($role) {
            CallRole::Patient, CallRole::Guardian, CallRole::Caregiver => PersonAccess::accessBasis($this->people->authorize($reader, $personId, Scope::Consults)),
            default => AccessBasis::Consult,
        };
    }
}
