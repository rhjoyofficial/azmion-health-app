<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Models\User;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Contracts\AidsOfCase;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Calls\Support\MayWatch;
use App\Modules\Foundation\SignIn\Surface;

/** The questions of ShowAidsForOffice and of its route, before anybody comes to that door. MayWatch refuses the own side too. */
final readonly class LinkOfCase implements AidsOfCase
{
    public function __construct(private ConsultStates $consults, private MayWatch $may) {}

    public function linkFor(User $reader, CaseKind $kind, string $caseId, ?string $consultId, ?string $bookingId = null): ?string
    {
        if (! Surface::Admin->accepts($reader->account_kind) || ! $reader->can(ShowDrafts::PERMISSION)) {
            return null;
        }
        $consultId ??= $bookingId === null ? null : $this->consults->idOfVisit($bookingId);

        return $consultId === null || ! $this->may->opensTalk($reader, $consultId, $kind, $caseId) ? null
            : "/admin/consults/{$consultId}/ai?".http_build_query(['case' => $kind->value, 'case_id' => $caseId]);
    }
}
