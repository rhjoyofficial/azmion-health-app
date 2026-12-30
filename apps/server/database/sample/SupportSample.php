<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Audit\AuditContext;
use App\Core\Sample\SampleTally;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Support\Actions\Chat\AnswerThread;
use App\Modules\Support\Actions\Chat\AskCallBack;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Actions\Complaints\MoveComplaint;
use App\Modules\Support\Actions\Complaints\ReplyToComplaint;
use App\Modules\Support\Actions\Contact\WriteContactMessage;
use App\Modules\Support\Actions\Reviews\GiveReview;
use App\Modules\Support\Actions\Reviews\PublishReview;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\ReviewSide;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sample conversations, complaints, reviews and messages of the contact page (plan-WP-15). They need the logins and the visits that are over,
 * and a reset takes them before both: a complaint names a visit, a conversation a login.
 *
 * All of it is made by the real Actions, so the desk shows what it would show of real people. No danger word: a seed wakes nobody. A
 * login that has a conversation or a complaint gets no more. The words say that they are samples.
 */
final class SupportSample extends SamplePart
{
    private const array TABLES = ['support_threads', 'support_messages', 'support_tasks', 'complaints', 'complaint_events', 'contact_messages', 'reviews'];

    protected function write(SampleTally $tally): void
    {
        $before = self::counts();
        [$pat, $cg, $ops] = array_map(fn (string $code): User => User::query()->where('email', LoginsSample::email($code))->where('is_sample', true)->sole(), ['PAT', 'CG', 'OPS']);

        if (DB::table('support_threads')->where('user_id', $pat->id)->doesntExist()) {
            $this->asNewRequest();
            app(WriteMessage::class)->handle($pat, 'নমুনা: আমার রসিদ কোথায় পাব?');
            app(AnswerThread::class)->handle($ops, (string) SupportThread::query()->where('user_id', $pat->id)->value('id'), 'নমুনা উত্তর: পেমেন্ট পাতায় প্রতিটি টাকার রসিদ আছে।', null);
        }
        if (DB::table('support_threads')->where('user_id', $cg->id)->doesntExist()) {
            $this->asNewRequest();
            app(WriteMessage::class)->handle($cg, 'নমুনা: মায়ের বুকিং কি আমি বদলাতে পারি?');
            // Eleven in the morning is inside the opening hours the seeders give.
            app(AskCallBack::class)->handle($cg, DhakaTime::fromDhaka(DhakaTime::date($this->clock->now()->addDay()).' 11:00'), 'নমুনা: ফোনে বুঝিয়ে দিলে ভালো হয়।');
        }
        $this->complaints($pat, $cg, $ops);
        $this->review($pat, $ops);
        if (DB::table('contact_messages')->where('is_sample', true)->doesntExist()) {
            $write = fn (string $topic, string $phone, string $words) => app(WriteContactMessage::class)->handle((string) Str::uuid7(), $topic, 'নমুনা দর্শনার্থী', $phone, null, $words, null, 'bn');
            $write('question', '+8801700000081', 'নমুনা: শুক্রবারে কি ডাক্তার দেখানো যায়?');
            $write('complaint', '+8801700000082', 'নমুনা: ফোন করেছিলাম, কেউ ধরেননি।');
        }

        foreach (self::counts() as $table => $count) {
            if ($count > $before[$table]) {
                $tally->add($table, $count - $before[$table]);
            }
        }
    }

    /** One of PAT about a visit, which waits; one of CG that is answered. */
    private function complaints(User $pat, User $cg, User $ops): void
    {
        if (DB::table('complaints')->where('raised_by', $pat->id)->doesntExist()) {
            $this->asNewRequest();
            $visit = DB::table('bookings')->where('booked_by_user_id', $pat->id)->where('person_id', DB::table('persons')->where('user_id', $pat->id)->value('id'))
                ->where('status', 'completed')->value('id');
            app(FileComplaint::class)->handle($pat, 'technical', 'নমুনা: কথা বলার সময় দুবার ছবি আটকে গিয়েছিল।', false, is_string($visit) ? $visit : null);
        }
        if (DB::table('complaints')->where('raised_by', $cg->id)->doesntExist()) {
            $this->asNewRequest();
            $case = app(FileComplaint::class)->handle($cg, 'other', 'নমুনা: অ্যাপে সময় বদলানোর বোতাম খুঁজে পাইনি।', false, null);
            app(MoveComplaint::class)->take($ops, $case->id);
            app(ReplyToComplaint::class)->resolve($ops, $case->id, 'নমুনা উত্তর: বুকিংয়ের পাতায় "সময় বদলান" চাপুন।', null, true);
        }
    }

    /** One of PAT that is published; with one review nothing is shown of the doctor (reviews.min_to_show). */
    private function review(User $pat, User $ops): void
    {
        $consult = DB::table('consults')->where('person_id', DB::table('persons')->where('user_id', $pat->id)->value('id'))->where('status', 'closed')
            ->whereNotNull('started_at')->whereNotNull('ended_at')->where('close_kind', '<>', 'unable_to_complete')->where('closed_at', '>', $this->clock->now()->subDays(ReviewSide::DAYS - 1))
            ->orderBy('closed_at')->value('id');
        if (! is_string($consult) || DB::table('reviews')->where('consult_id', $consult)->exists()) {
            return;
        }
        $this->asNewRequest();
        app(GiveReview::class)->handle($pat, $consult, 5, 'নমুনা: সময়মতো কল করেছেন, বুঝিয়ে বলেছেন।');
        app(PublishReview::class)->withWords($ops, (string) DB::table('reviews')->where('consult_id', $consult)->value('id'));
    }

    /**
     * Also what somebody made on the pages since: every case of a sample login or a sample person, and what a sample login opened from the
     * contact page. The lines go with their case; the guards let them go only while SampleRunner holds the door open.
     */
    protected function remove(SampleTally $tally): void
    {
        $users = fn (): Builder => DB::table('users')->select('id')->where('is_sample', true);
        $persons = fn (): Builder => DB::table('persons')->select('id')->where('is_sample', true);
        $complaints = DB::table('complaints')->whereIn('raised_by', $users())->pluck('id')->all();
        $this->delete($tally, 'support_tasks', fn (Builder $q) => $q->whereIn('user_id', $users())->orWhereIn('person_id', $persons())
            ->orWhere(fn (Builder $of) => $of->where('source_type', 'complaint')->whereIn('source_id', $complaints))
            ->orWhere(fn (Builder $of) => $of->where('source_type', 'contact_message')->whereIn('source_id', DB::table('contact_messages')->select('id')->where('is_sample', true))));
        $this->delete($tally, 'reviews', fn (Builder $q) => $q->whereIn('author_user_id', $users())->orWhereIn('consult_id', DB::table('consults')->select('id')->whereIn('person_id', $persons())));
        $this->delete($tally, 'doctor_ratings', fn (Builder $q) => $q->whereIn('doctor_id', DB::table('doctors')->select('id')->where('is_sample', true)));
        $this->delete($tally, 'complaints', fn (Builder $q) => $q->whereIn('id', $complaints));
        $this->delete($tally, 'contact_messages', fn (Builder $q) => $q->where('is_sample', true));
        $this->delete($tally, 'support_threads', fn (Builder $q) => $q->whereIn('user_id', $users()));
    }

    private function asNewRequest(): void
    {
        app(AuditContext::class)->setActingForPersonId(null);
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        return array_combine(self::TABLES, array_map(fn (string $table): int => DB::table($table)->count(), self::TABLES));
    }
}
