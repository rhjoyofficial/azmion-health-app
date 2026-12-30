<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\NoticeKeys;
use App\Core\Sample\SampleMode;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\CaseNumber;
use App\Modules\Support\Support\ContactNews;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\Urgent;
use Illuminate\Support\Facades\DB;

/**
 * Somebody writes to us without a login (plan-WP-15 decision 32). Everybody gets the same answer, a number, and **nothing goes to the
 * phone or the mail address that was typed**: it can be anybody's. The id comes with the form, so a second press is the same message.
 */
final class WriteContactMessage
{
    /** As the database has them (015020). */
    public const array TOPICS = ['question', 'complaint', 'shown_in_video', 'my_data', 'other'];

    public const int MOST_LETTERS = 2000;

    private const int MOST_A_DAY = 3;

    private const int DUE_HOURS = 24;

    public function __construct(
        private readonly NoticeKeys $keys,
        private readonly CaseNumber $numbers,
        private readonly Urgent $urgent,
        private readonly ContactNews $news,
        private readonly Clock $clock,
        private readonly SampleMode $sample,
    ) {}

    /**
     * @param  string  $id  of the form; the row gets it
     * @param  string|null  $phone  E.164; one of phone and mail is there
     * @param  string|null  $videoId  a public video, only with its topic
     *
     * @throws SupportProblem
     */
    public function handle(string $id, string $topic, string $name, ?string $phone, ?string $email, string $words, ?string $videoId, string $locale): ContactMessage
    {
        $hash = $phone === null ? null : BlindIndex::of(BlindIndex::PHONE, $phone);

        return DB::transaction(function () use ($id, $topic, $name, $phone, $hash, $email, $words, $videoId, $locale): ContactMessage {
            // Two presses of one form, and two forms of one number, one after the other: each writes its row of notice_keys, so the second
            // waits for the first and never counts on an old picture. The form first, always.
            $now = $this->clock->now();
            $this->keys->turn("contact.form:{$id}", $now);
            $there = ContactMessage::query()->find($id);
            if ($there !== null) {
                return $there->body_enc === $words && $there->topic === $topic ? $there : throw new SupportProblem('contact_sent', values: ['number' => $there->number]);
            }
            if ($hash !== null) {
                $this->keys->turn('contact.phone:'.bin2hex($hash), $now);
                $today = ContactMessage::query()->whereRaw('phone_hash = decode(?, \'hex\')', [bin2hex($hash)])->where('created_at', '>=', DhakaTime::dayStart($now))->count();
                if ($today >= self::MOST_A_DAY) {
                    throw new SupportProblem('contact_enough', 429, 'phone', ['n' => self::MOST_A_DAY]);
                }
            }
            $alarm = $this->urgent->columns($words, $now);
            $message = ContactMessage::query()->create([
                'id' => $id, 'number' => $this->numbers->forContactMessage(), 'topic' => $topic, 'name_enc' => $name, 'phone_enc' => $phone, 'phone_hash' => $hash,
                'email_enc' => $email, 'body_enc' => $words, 'video_id' => $topic === 'shown_in_video' ? $videoId : null, 'locale' => $locale, 'status' => 'open', 'is_sample' => $this->sample->isOn(),
                'due_at' => $now->addHours(self::DUE_HOURS), 'created_at' => $now, 'updated_at' => $now, ...$alarm,
            ])->refresh();
            if (ContactReaders::isPrivate($message)) {
                $this->news->waits($message);
            }
            if ($alarm !== []) {
                if (ContactReaders::isPrivate($message)) {
                    $this->news->danger($message);
                }
                Urgent::ring();
            }

            return $message;
        }, 3);
    }
}
