<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Papers;

use App\Core\Audit\AuditLogger;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Events\ConsultFileShared;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\NextMoment;
use App\Modules\Calls\Support\SentPaper;
use App\Modules\Vault\Actions\Items\KeepConsultPaper;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\StoredPage;
use Illuminate\Support\Facades\DB;

/**
 * Makes a picture that is stored already the paper of a consult (plan-WP-16 decision 19). Under the locks everything is asked again:
 * while the picture was drawn, the consult may have been closed and the right be gone. The locks: person, consult, upload.
 */
final class KeepPaper
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly BesideTheCall $beside,
        private readonly PersonRow $people,
        private readonly ConsultRows $rows,
        private readonly KeepConsultPaper $record,
        private readonly NextMoment $moments,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws CallProblem */
    public function handle(User $user, string $consultId, string $uploadId, StoredPage $page): SentPaper
    {
        return DB::transaction(fn (): SentPaper => $this->write($user, $consultId, $uploadId, $page), 3);
    }

    private function write(User $user, string $consultId, string $uploadId, StoredPage $page): SentPaper
    {
        $this->people->lock(Consult::query()->findOrFail($consultId, ['id', 'person_id'])->person_id);
        $consult = $this->rows->lock($consultId);
        $role = $this->mayEnter->assert($user, $consult);
        $this->beside->assertOpen($consult, $role);

        $paper = $this->record->handle($user, $consult->person_id, $consult->id, $uploadId, $page, $this->title($consult), $role === CallRole::Doctor);
        $line = CallMessage::query()->create([
            'consult_id' => $consult->id, 'sender_user_id' => $user->id, 'file_id' => $paper->fileId, 'sent_at' => $this->moments->of($consult->id),
        ]);
        $this->audit->audit('call.paper_sent', $line);
        DB::afterCommit(static fn () => ConsultFileShared::dispatch($line->consult_id, $line->id));

        return new SentPaper($line, $paper);
    }

    /** Never the name the file had: it is health data nobody needs (plan-WP-18 decision 6). */
    private function title(Consult $consult): string
    {
        return Words::get('call.papers.record_title', ['number' => CallMessage::query()->where('consult_id', $consult->id)->whereNotNull('file_id')->count() + 1]);
    }
}
