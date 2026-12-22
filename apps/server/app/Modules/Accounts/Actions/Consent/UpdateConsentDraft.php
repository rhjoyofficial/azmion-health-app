<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTexts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Edits one language of a draft consent text (AD-36, plan-WP-08 decision 25). The title and the text belong to the
 * language; the purposes belong to the version, so both languages take them. A published or retired text is evidence
 * and is refused here and by the database. The audit row says that the words changed and why, never the words.
 */
final class UpdateConsentDraft
{
    public function __construct(private readonly ConsentTexts $texts, private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $purposes
     *
     * @throws AccountsProblem consent_text_frozen (409), consent_purpose_dropped (422)
     * @throws ModelNotFoundException<ConsentDocument> no such text
     */
    public function handle(string $documentId, array $purposes, string $title, string $body, string $reason): void
    {
        $key = (string) ConsentDocument::query()->findOrFail($documentId)->key;

        DB::transaction(function () use ($key, $documentId, $purposes, $title, $body, $reason): void {
            $rows = $this->texts->lock($key);
            $draft = $rows->firstWhere('id', $documentId) ?? throw new NotFoundHttpException;
            if ($draft->status !== 'draft') {
                throw new AccountsProblem('consent_text_frozen', 409);
            }
            $this->texts->assertKept($rows->firstWhere('version', '<', $draft->version)->purposes ?? [], $purposes);

            $ordered = $this->texts->ordered($purposes);
            foreach ($rows->where('version', $draft->version) as $row) {
                $row->forceFill(['purposes' => $ordered, ...($row->is($draft) ? ['title' => $title, 'body' => $body] : [])])->save();
            }
            $this->audit->audit('consent_text.updated', $draft, after: ['version' => $draft->version, 'locale' => $draft->locale], reason: $reason);
        }, 2);
    }
}
