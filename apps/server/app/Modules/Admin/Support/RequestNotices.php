<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Admin\Models\RecordingRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The answer to a request for a recording, to whoever asked (plan-WP-16, "Notices"). In the app; it names no consult and no illness. */
final class RequestNotices
{
    public const string READY = 'recording.request_ready';

    public const string REFUSED = 'recording.request_refused';

    public function __construct(private readonly Notifier $notifier) {}

    /** @param  CarbonImmutable|null  $until  until when it can be watched; null: it was refused */
    public function answered(RecordingRequest $request, ?CarbonImmutable $until): void
    {
        $consult = DB::table('recordings as r')->join('consults as c', 'c.id', '=', 'r.consult_id')->where('r.id', $request->recording_id)->first(['c.id', 'c.person_id']);
        $user = User::query()->where('status', 'active')->find($request->requested_by);
        if ($user === null || $consult === null) {
            return;
        }
        $key = $until === null ? self::REFUSED : self::READY;
        BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, $key, $until === null ? [] : ['date' => DateFormat::date($until)],
            new NotificationLink('recording', (string) $consult->id), (string) $consult->person_id, once: "{$key}:{$request->id}"));
    }
}
