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
            $picture = $this->reencoder->reencode($photo, new ImageLimits(downscale: true, onWhite: true));
        } catch (FileRefused $refused) {
            throw EvidenceRefused::because($refused);
        }

        DB::transaction(function () use ($picture, $kind, $oldPhone, $typed, $new): void {
            $evidenceId = (string) Str::uuid7();
            $file = $this->files->storeGenerated(ObjectPath::identityEvidence($evidenceId), $picture->bytes, $picture->mime);
            (new PhoneChangeEvidence)->forceFill(['id' => $evidenceId, 'request_id' => null, 'file_id' => $file->id, 'kind' => $kind])->save();

            // Both on every submit, so the work tells nobody which of them found an account. The second is the way back: the
            // number that was typed is the one just proven, and a locked account is marked with it (ReturnMark).
            $byNumber = $this->account('users.phone_hash', $oldPhone);
            $byMark = $this->account('users.frozen_phone_hash', $new);
            $returns = hash_equals($new, $oldPhone);
            $account = $returns ? $byMark : $byNumber;
            $matches = $typed->matches($account['name'] ?? null, $account['birth_date'] ?? null);

            OpenSupportNumberMoveJob::dispatch($evidenceId, $account['id'] ?? null, $oldPhone, $new, $matches['name'], $matches['birth_date'], $returns)->afterCommit();
        });
    }

    /**
     * The patient account that has this number in $column, with the name and birth date of its person.
     *
     * @return array{id: string, name: string|null, birth_date: string|null}|null
     */
    private function account(string $column, string $phone): ?array
    {
        $row = User::query()->leftJoin('persons', 'persons.user_id', '=', 'users.id')
            ->where($column, Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
            ->where('users.account_kind', 'patient')->whereIn('users.status', OpenSupportNumberMoveJob::STATUSES)
            ->orderBy('users.id')->toBase()->first(['users.id', 'persons.display_name', 'persons.birth_date']);
        if ($row === null) {
            return null;
        }
        $born = data_get($row, 'birth_date');

        return ['id' => (string) data_get($row, 'id'), 'name' => data_get($row, 'display_name'), 'birth_date' => $born === null ? null : substr((string) $born, 0, 10)];
    }

    /**
     * The new number holds a patient account: its holder proved the SIM and may know. A number that waits in an open request
     * is NOT refused (review RW8D2, L-1): that would tell that the old number typed before has an account.
     */
    private function newNumberTaken(string $new): bool
    {
        return User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $new)))->where('account_kind', 'patient')->exists();
    }
}
