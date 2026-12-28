<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\TemplateStatus;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Back to the old text" (plan-WP-15 decision 19): the words of an ended version are published as a new version, because the numbers of
 * sent messages point at the old one. The same rules, the same step-up. A draft that waits stays as it is.
 */
final class RestoreText
{
    public function __construct(private readonly TextRules $rules, private readonly StepUpGate $stepUp, private readonly AuditLogger $audit) {}

    /**
     * @throws StaleWrite
     * @throws ValidationException
     */
    public function handle(User $admin, string $id, ?string $shown, ?int $acceptedParts): void
    {
        PublishText::mayPublish($admin, $this->stepUp);
        $asked = NotificationTemplate::query()->findOrFail($id);

        try {
            DB::transaction(function () use ($admin, $asked, $shown, $acceptedParts): void {
                $now = TextVersions::lock($asked, $shown);
                $old = $asked->fresh() ?? throw new StaleWrite;
                if ($old->status !== TemplateStatus::Retired) {
                    throw ValidationException::withMessages(['form' => Words::get('message_texts.error.not_old')]);
                }
                if ($now->live !== null && $now->live->title === $old->title && $now->live->body === $old->body) {
                    throw ValidationException::withMessages(['form' => Words::get('message_texts.error.same_words')]);
                }
                $this->rules->check($old, $now->live, $old->title, $old->body, isOld: true);
                $this->rules->checkCost($old, $old->body, $acceptedParts);

                $new = (new NotificationTemplate)->forceFill([
                    ...TextVersions::of($old), 'version' => TextVersions::nextNumber($old),
                    'title' => $old->title, 'body' => $old->body, 'edited_by' => $admin->id,
                ]);
                PublishText::replace($now->live, $new);
                $this->audit->audit('message_text.restored', $new,
                    before: ['version' => $old->version],
                    after: [...TextVersions::of($new), 'version' => $new->version]);
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw new StaleWrite;
        }
    }
}
