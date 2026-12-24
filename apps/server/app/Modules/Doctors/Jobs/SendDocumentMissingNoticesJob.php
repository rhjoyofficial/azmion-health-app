<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\Notify\NotificationLink;
use App\Core\Queues\QueueName;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\RequiredDocuments;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * "We now need one more document from you" to every doctor who works here and lacks it, after an admin made a type required
 * (plan-WP-11 decision 20). At most once for one doctor and one type, also when the switch goes off and on again: the notice
 * carries the type as its link, and a doctor who has such a notice is passed over. Who lacks it is asked when the job runs,
 * so a switch that was turned back meanwhile tells nobody.
 */
final class SendDocumentMissingNoticesJob implements ShouldQueue
{
    use Queueable;

    public const string NOTICE = 'doctor.document_missing';

    public const string LINK = 'doctor_document_type';

    private const int CHUNK = 200;

    public int $tries = 3;

    /** @var list<int> spec/01 section 7 */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly string $code)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    /** After the commit, never before: an earlier run would still see the old list. */
    public static function queueFor(string $code): void
    {
        DB::afterCommit(static fn () => self::dispatch($code));
    }

    public function handle(RequiredDocuments $documents): void
    {
        $type = DoctorDocumentType::query()->where('code', $this->code)->first();
        if ($type === null) {
            return;
        }
        $after = null;
        do {
            $rows = DB::query()->fromSub($documents->tasks($this->code), 't')->join('doctors as d', 'd.id', '=', 't.doctor_id')
                ->when($after !== null, fn ($query) => $query->where('d.id', '>', $after))
                ->orderBy('d.id')->limit(self::CHUNK)->get(['d.id', 'd.user_id']);
            foreach ($rows as $row) {
                $this->tell((string) $row->user_id, $type);
                $after = (string) $row->id;
            }
        } while ($rows->count() === self::CHUNK);
    }

    private function tell(string $userId, DoctorDocumentType $type): void
    {
        DB::transaction(function () use ($userId, $type): void {
            // Two runs for one type meet here, so the second one sees the notice of the first: it is written before the lock goes.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::NOTICE.$type->id.$userId]);
            $link = new NotificationLink(self::LINK, $type->id);
            $told = DB::table('notifications')->where('user_id', $userId)->where('template_key', self::NOTICE)
                ->whereRaw('data @> ?::jsonb', [json_encode($link->toArray(), JSON_THROW_ON_ERROR)])->exists();
            if (! $told) {
                DoctorNotices::sendNow($userId, self::NOTICE, link: $link);
            }
        });
    }
}
