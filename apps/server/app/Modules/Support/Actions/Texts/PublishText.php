<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\TemplateStatus;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Makes the draft the text that is sent from now on (AD-37, plan-WP-15 decision 19). Only an admin, with a fresh step-up, and only the
 * words that stood on their page. The old text ends and the new one begins in one transaction, so there is always exactly one: a
 * message that is written meanwhile gets the old words or the new ones.
 */
final class PublishText
{
    public function __construct(private readonly TextRules $rules, private readonly StepUpGate $stepUp, private readonly AuditLogger $audit) {}

    /**
     * @throws StaleWrite
     * @throws ValidationException
     */
    public function handle(User $admin, string $id, ?string $shown, ?int $acceptedParts): void
    {
        self::mayPublish($admin, $this->stepUp);
        $any = NotificationTemplate::query()->findOrFail($id);

        try {
            DB::transaction(function () use ($any, $shown, $acceptedParts): void {
                $now = TextVersions::lock($any, $shown);
                $draft = $now->draft ?? throw ValidationException::withMessages(['form' => Words::get('message_texts.error.no_draft')]);
                if ($now->live !== null && $now->live->title === $draft->title && $now->live->body === $draft->body) {
                    throw ValidationException::withMessages(['form' => Words::get('message_texts.error.same_words')]);
                }
                $this->rules->check($any, $now->live, $draft->title, $draft->body);
                $this->rules->checkCost($any, $draft->body, $acceptedParts);

                self::replace($now->live, $draft);
                $this->audit->audit('message_text.published', $draft,
                    before: $now->live === null ? [] : ['version' => $now->live->version],
                    after: [...TextVersions::of($draft), 'version' => $draft->version]);
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw new StaleWrite;
        }
    }

    /** The route asks both as well; an address or a job that is added later cannot forget them. */
    public static function mayPublish(User $admin, StepUpGate $stepUp): void
    {
        Gate::forUser($admin)->authorize(SupportPermissions::TEXTS_PUBLISH);
        if (! $stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
    }

    /** The old one first: the database lets no two published ones stand, not even inside this transaction. */
    public static function replace(?NotificationTemplate $live, NotificationTemplate $next): void
    {
        $live?->forceFill(['status' => TemplateStatus::Retired])->save();
        $next->forceFill(['status' => TemplateStatus::Published])->save();
        ETag::touch('notification_templates', $next->id);
    }
}
