<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Files\Models\StoredFile;
use App\Core\Files\Scan\ScanState;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The scanner refused an uploaded file, or could not read it to the end (plan-WP-25 decision 25). Whoever sent it hears what to do, once for each file; the admins hear it
 * once a day for each sender, so that a hundred bad files are no hundred notices. No name of the file and nothing of what was found: that
 * stands in the audit log (`file.refused`, `file.unchecked`).
 */
final class TellOfRefusedFileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly string $fileId)
    {
        $this->onQueue(QueueName::Default->value);
    }

    public function handle(Notifier $notifier, Clock $clock): void
    {
        $file = StoredFile::query()->findOrFail($this->fileId);
        if (! $file->scan_state->isStopped()) {
            return;
        }
        [$toSender, $toAdmins] = $file->scan_state === ScanState::Refused
            ? ['files.refused', 'security.file_refused']
            : ['files.unchecked', 'security.file_unchecked'];
        $sender = $file->uploaded_by;
        $user = $sender === null ? null : User::query()->where('status', '<>', 'erased')->find($sender);
        if ($user !== null) {
            self::tell($notifier, $user, $toSender, $file->id);
        }
        $day = DhakaTime::date($clock->now());
        foreach (SecurityNotices::activeAdmins() as $admin) {
            self::tell($notifier, $admin, $toAdmins, ($sender ?? 'nobody').":{$day}");
        }
    }

    private static function tell(Notifier $notifier, User $to, string $key, string $about): void
    {
        try {
            $notifier->notify($to, $key, channels: [], once: "{$key}:{$about}:{$to->id}");
        } catch (TemplateNotFound) {
            // No published words: the file stays shut all the same, and its page says so.
        }
    }
}
