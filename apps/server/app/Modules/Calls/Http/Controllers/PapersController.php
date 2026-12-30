<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Calls\Actions\Papers\OpenPaper;
use App\Modules\Calls\Actions\Papers\ReadPapers;
use App\Modules\Calls\Actions\Papers\SendPaper;
use App\Modules\Calls\Http\Requests\SendPaperRequest;
use App\Modules\Calls\Http\Support\CallDoors;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Http\Support\Senders;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallReads;
use App\Modules\Calls\Support\SentPaper;
use App\Modules\Vault\Support\UploadProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The papers beside a call, for the patient's side, a guest and the doctor (CallPapers in calls-pages.d.ts). */
final class PapersController
{
    private const array NOT_KEPT = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly Senders $senders, private readonly FileStore $files) {}

    public function index(Request $request, ReadPapers $read, BesideTheCall $beside, CallReads $reads): JsonResponse
    {
        $call = CallRequest::of($request);
        if ($beside->mayRead($call->consult, $call->role)) {
            $reads->log($call->user, $call->consult, $call->role);
        }

        return new JsonResponse([
            'papers' => $this->rows($read->handle($call->user, $call->consult, $call->role), $call->doors),
            'isOpen' => $beside->isOpen($call->consult, $call->role),
        ], 200, self::NOT_KEPT);
    }

    public function store(SendPaperRequest $request, SendPaper $send): JsonResponse
    {
        $call = CallRequest::of($request);
        $paper = UploadProblem::answer(fn (): SentPaper => $send->handle($call->user, $call->consult, $request->picture()));

        return new JsonResponse($this->rows([$paper], $call->doors)[0], 201, self::NOT_KEPT);
    }

    public function file(Request $request, string $file, OpenPaper $open): StreamedResponse
    {
        $user = $request->user();

        return $user instanceof User ? $open->handle($request, $user, $file, $request->routeIs('console.*')) : throw new NotFoundHttpException;
    }

    /**
     * @param  list<SentPaper>  $papers
     * @return list<array<string, mixed>>
     */
    private function rows(array $papers, CallDoors $doors): array
    {
        $senders = $this->senders->of(array_map(static fn (SentPaper $paper): string => $paper->line->sender_user_id, $papers));
        $files = StoredFile::query()->whereIn('id', array_map(static fn (SentPaper $paper): ?string => $paper->line->file_id, $papers))->whereNull('deleted_at')->get()->keyBy('id');
        $route = $doors === CallDoors::Doctor ? 'console.calls.papers.file' : 'app.calls.papers.file';

        return array_map(function (SentPaper $paper) use ($senders, $files, $route): array {
            $file = $files->get($paper->line->file_id);

            return [
                'id' => $paper->line->id,
                'title' => $paper->item === null ? Words::get('call.papers.removed') : $paper->item->title,
                'name' => $senders[$paper->line->sender_user_id]['name'],
                'sentAt' => $paper->line->sent_at->toIso8601ZuluString(),
                'kind' => 'image',
                'url' => $file === null || $paper->item === null ? null : $this->files->link($file, $route),
            ];
        }, $papers);
    }
}
