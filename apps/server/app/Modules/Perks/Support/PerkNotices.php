<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;

/** What a login is told about its tokens: in the app alone, without a sum or a consult, and never as an offer (plan-WP-14, "Notices"). */
final readonly class PerkNotices
{
    public const string TOKENS_ARRIVED = 'perks.tokens_arrived';

    public function __construct(private Notifier $notifier) {}

    /** After the commit. $event: the same one is told once. */
    public function tell(string $userId, string $key, string $event): void
    {
        $user = User::query()->find($userId);
        if ($user !== null) {
            // The tokens are there already: a notice that fails is written down and spoils nothing.
            rescue(function () use ($user, $key, $event): void {
                try {
                    $this->notifier->notify($user, $key, once: "{$key}:{$event}:{$user->id}");
                } catch (TemplateNotFound) {
                    // Not seeded yet.
                }
            });
        }
    }
}
