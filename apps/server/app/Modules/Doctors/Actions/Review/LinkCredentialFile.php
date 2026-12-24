<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Support\DoctorProblem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The link to a document for a reviewer who said why (plan-WP-11 decision 14). Who may, whether a reason is asked, and
 * where the reason waits, is CredentialFileAnswer's: the page, this and the answer all ask the same class.
 */
final class LinkCredentialFile
{
    public function __construct(private readonly CredentialFileAnswer $answer) {}

    /** @throws NotFoundHttpException|DoctorProblem */
    public function handle(User $reviewer, StoredFile $file, ?string $reason): string
    {
        return $this->answer->linkWithReason($reviewer, $file, $reason);
    }
}
