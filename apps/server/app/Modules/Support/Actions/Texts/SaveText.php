<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateStatus;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes the draft of one text (AD-37, plan-WP-15 decision 19): a new version beside the published one, or new words for the draft
 * that is there. Nobody gets it before an admin publishes it.
 */
final class SaveText
{
    public function __construct(private readonly TextRules $rules, private readonly AuditLogger $audit) {}

    /**
     * @throws StaleWrite somebody saved or published since the page was opened
     * @throws ValidationException the words may not stand there
     */
    public function handle(User $writer, string $id, ?string $title, string $body, ?string $shown): void
    {
        $any = NotificationTemplate::query()->findOrFail($id);
        $title = $any->channel === NotifyChannel::Sms ? null : trim((string) preg_replace('/\s+/u', ' ', (string) $title));
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));

        try {
            DB::transaction(function () use ($writer, $any, $title, $body, $shown): void {
                $now = TextVersions::lock($any, $shown);
                $this->rules->check($any, $now->live, $title, $body);

                $before = $now->draft ?? $now->live;
                if ($before !== null && $before->title === $title && $before->body === $body) {
                    if ($now->draft === null) {
                        throw ValidationException::withMessages(['body' => Words::get('message_texts.error.nothing_changed')]);
                    }

                    return;
                }

                $draft = $now->draft ?? (new NotificationTemplate)->forceFill([
                    ...TextVersions::of($any), 'version' => TextVersions::nextNumber($any), 'status' => TemplateStatus::Draft,
                ]);
                $draft->forceFill(['title' => $title, 'body' => $body, 'edited_by' => $writer->id])->save();
                ETag::touch('notification_templates', $draft->id);
                // The words themselves stand in the row, never in the audit log.
                $this->audit->audit('message_text.saved', $draft, after: [...TextVersions::of($draft), 'version' => $draft->version]);
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw new StaleWrite;
        }
    }
}
