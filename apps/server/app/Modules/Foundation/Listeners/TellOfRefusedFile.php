<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Listeners;

use App\Core\Files\Events\FileScanned;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The scanner refused an uploaded file, or could not read it to the end (plan-WP-25 decision 25). Whoever sent it hears what to do, once for each file; the admins hear it
 * once a day for each sender, so that a hundred bad files are no hundred notices. No name of the file and nothing of what was found: that
 * stands in the audit log (`file.refused`, `file.unchecked`).
 */
final class TellOfRefusedFile implements ShouldQueue
{
    public const string SENDER = 'files.';

    public const string ADMINS = 'security.file_';

    public string $queue = QueueName::Default->value;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly Notifier $notifier, private readonly Clock $clock) {}

    public function shouldQueue(FileScanned $event): bool
    {
        return $event->state->isStopped();
    }

    public function handle(FileScanned $event): void
    {
        $sender = StoredFile::query()->findOrFail($event->fileId)->uploaded_by;
        $user = $sender === null ? null : User::query()->where('status', '<>', 'erased')->find($sender);
        if ($user !== null) {
            $this->tell($user, self::SENDER.$event->state->value, $event->fileId);
        }
        $day = DhakaTime::date($this->clock->now());
        foreach (SecurityNotices::activeAdmins() as $admin) {
            $this->tell($admin, self::ADMINS.$event->state->value, ($sender ?? 'nobody').":{$day}");
        }
    }

    private function tell(User $to, string $key, string $about): void
    {
        try {
            $this->notifier->notify($to, $key, channels: [], once: "{$key}:{$about}:{$to->id}");
        } catch (TemplateNotFound) {
            // No published words: the file stays shut all the same, and its page says so.
        }
    }
}
