<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\EvidenceRefused;
use App\Modules\Accounts\Support\TypedIdentity;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A guest's lost-number request (plan-WP-08 decision 37, FL-38 step 5). The guest proved the NEW number; the single-use
 * ticket of that proof is spent first, so one code pays for one upload.
 *
 * No answer here may tell whether the OLD number holds an account, neither by its words nor by its time. So both branches
 * do the same work in the same order: ticket, new number, re-encode, store, evidence row, one look-up, one comparison, one
 * queued job. What only a match needs (the request row, the warnings to the owner) is the job's, after the answer. The two
 * refusals that exist are decided before the old number is read: the NEW number cannot be used, or the photo cannot.
 */
final class StartSupportNumberMove
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly ImageReencoder $reencoder,
        private readonly FileStore $files,
    ) {}

    /**
     * @param  string  $oldPhone  E.164 (the Form Request parsed it)
     * @param  string  $kind  phone_change_evidence.kind
     * @param  string  $photo  the uploaded bytes, never stored as they came
     *
     * @throws CodeProblem|AccountsProblem|EvidenceRefused
     */
    public function handle(Surface $surface, string $ticket, string $oldPhone, TypedIdentity $typed, string $kind, string $photo): void
    {
        $state = $this->tickets->consume($ticket, TicketKind::PhoneMove, $surface)->getAttribute('state_enc');
        $new = is_array($state) && is_string($state[CheckNumberMoveCode::PHONE] ?? null) ? $state[CheckNumberMoveCode::PHONE] : throw CodeProblem::ticketInvalid();
        if ($this->newNumberTaken($new)) {
            throw new AccountsProblem('phone_move_unavailable');
        }

        try {
            $picture = $this->reencoder->reencode($photo, new ImageLimits(downscale: true));
        } catch (FileRefused $refused) {
            throw EvidenceRefused::because($refused);
        }

        DB::transaction(function () use ($picture, $kind, $oldPhone, $typed, $new): void {
            $evidenceId = (string) Str::uuid7();
            $file = $this->files->storeGenerated(ObjectPath::identityEvidence($evidenceId), $picture->bytes, $picture->mime);
            (new PhoneChangeEvidence)->forceFill(['id' => $evidenceId, 'request_id' => null, 'file_id' => $file->id, 'kind' => $kind])->save();

            $account = User::query()->leftJoin('persons', 'persons.user_id', '=', 'users.id')
                ->where('users.phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $oldPhone)))
                ->where('users.account_kind', 'patient')->whereIn('users.status', OpenSupportNumberMoveJob::STATUSES)
                ->toBase()->first(['users.id', 'persons.display_name', 'persons.birth_date']);
            $matches = $typed->matches($account?->display_name, $account === null ? null : substr((string) $account->birth_date, 0, 10));

            OpenSupportNumberMoveJob::dispatch($evidenceId, $account?->id, $oldPhone, $new, $matches['name'], $matches['birth_date'])->afterCommit();
        });
    }

    /** The new number holds a patient account, or waits in an open request: one answer for both, and none about the old number. */
    private function newNumberTaken(string $new): bool
    {
        $hash = Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $new));

        return User::query()->where('phone_hash', $hash)->where('account_kind', 'patient')->exists()
            || PhoneChangeRequest::query()->where('new_phone_hash', $hash)->where('method', 'support_check')->whereIn('status', ['pending', 'verified'])->exists();
    }
}
