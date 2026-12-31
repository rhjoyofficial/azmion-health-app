<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/** The keys of the permission matrix that the routes of a call ask (M05). The object rule behind each of them is MayEnter. */
final class CallPermissions
{
    /** Come into a call, look at it, and everything a person in it does for the call itself. */
    public const string JOIN = 'calls.join_token.get';

    public const string END = 'calls.call.end';

    public const string INVITE = 'calls.call.invite';

    public const string CHAT = 'calls.chat.use';

    public const string CHECKLIST = 'calls.checklist.fill';

    /** The yes of a patient by voice (decision 24). */
    public const string SPOKEN_CONSENT = 'calls.spoken_consent.record';

    /** Watch a recording; as whom and how much of it is MayWatch. */
    public const string WATCH = 'calls.recordings.watch';

    /** Say how calls are recorded (CR-10). */
    public const string RULES = 'calls.recording_mode.change';

    /** The numbers and states of calls, for the office. */
    public const string QUALITY = 'calls.quality.read';
}
