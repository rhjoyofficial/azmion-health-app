<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\AI\Actions\RunTask;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiJob;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;

/** A patient, the published danger signs and topics, and the practice AI, for the tests of the helper (WP-21a). All words are made up. */
final class HelperScene
{
    /** An ordinary question. No log, notice, address or event may ever repeat it. */
    public const string ASKED = 'What helps against a dry throat in winter?';

    public const string DANGER = 'My father has chest pain since an hour';

    /** What the medical lead has approved. */
    public const string TEXT = 'Drink enough water and rest your voice.';

    public string $talkId = '';

    private function __construct(public readonly TestClock $clock, public readonly AiServiceFake $ai, public readonly User $user, public readonly Person $person) {}

    /** Noon in Dhaka, and a login that can open the addresses. */
    public static function signedUp(): self
    {
        return self::world(FlowsFixtures::boot(), BookingFixtures::signedUp(...));
    }

    /** The rows for a race, inside the transaction that commits them. */
    public static function forARace(): self
    {
        return self::world(TestClock::install('2027-01-15 06:00:00'), BookingFixtures::patient(...));
    }

    /** @param  Closure(): array{0: User, 1: Person}  $patient */
    private static function world(TestClock $clock, Closure $patient): self
    {
        Queue::fake();
        (new ConsentDocumentSeeder)->run();
        SupportFixtures::dangerList();
        self::topics();
        $ai = AiServiceFake::boot();
        $ai->results['triage'] = ['level' => 'normal'];
        $ai->results['patient_chat_answer'] = ['topic' => 'dry_throat', 'speciality' => null];
        [$user, $person] = $patient();
        DB::table('users')->where('id', $user->id)->update(['locale' => 'en']);

        return new self($clock, $ai, $user->refresh(), $person);
    }

    /** @param  list<array<string, mixed>>|null  $topics */
    public static function topics(?array $topics = null): string
    {
        return RuleSetFixtures::activeSet(RuleSetKind::HelperTopics, $topics ?? [[
            'code' => 'dry_throat', 'title_en' => 'Dry throat', 'title_bn' => 'গলা শুকিয়ে যাওয়া', 'body_en' => self::TEXT, 'body_bn' => 'পর্যাপ্ত পানি পান করুন।',
            'phrases_en' => '{"dry throat"}', 'phrases_bn' => '{"গলা শুকিয়ে"}',
        ]]);
    }

    /** @param  array<string, mixed>  $data */
    public function call(string $method, string $address, array $data = [], ?User $as = null): TestResponse
    {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($as ?? $this->user, Surface::PatientWeb);

        return test()->flushHeaders()->json($method, "/app/helper/{$address}", $data);
    }

    /** Makes a talk old: closed, and quiet for so long ("400 days"). */
    public static function grownOld(string $talkId, string $since): void
    {
        DB::table('ai_chat_sessions')->where('id', $talkId)->update(['started_at' => DB::raw("now() - interval '{$since}' - interval '1 hour'"), 'last_message_at' => DB::raw("now() - interval '{$since}'"),
            'closed_at' => DB::raw("now() - interval '{$since}'")]);
    }

    public function open(?User $as = null, ?string $personId = null): string
    {
        return $this->talkId = (string) $this->call('POST', 'talks', ['person' => $personId ?? $this->person->id], $as)->assertCreated()->json('id');
    }

    /** The page, as somebody. */
    public function page(?User $as = null, ?string $address = null): TestResponse
    {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($as ?? $this->user, Surface::PatientWeb);

        return test()->withoutVite()->flushHeaders()->get($address ?? "/app/helper?person={$this->person->id}");
    }

    /** One line into the talk of now, opened when there is none. */
    public function say(string $text, ?string $key = null): TestResponse
    {
        if ($this->talkId === '') {
            $this->open();
        }

        return $this->call('POST', "talks/{$this->talkId}/messages", ['text' => $text, 'clientKey' => $key ?? (string) Str::uuid7()]);
    }

    /** What stands in the talk: [kind, words, reason of a no]. @return list<array{0: string, 1: string, 2: string|null}> */
    public function lines(?User $as = null): array
    {
        return array_map(static fn (array $line): array => [$line['kind'], $line['text'], $line['refusedFor']], $this->call('GET', "talks/{$this->talkId}", as: $as)->assertOk()->json('lines'));
    }

    /** @return list<string> the kinds alone */
    public function kinds(): array
    {
        return array_column($this->lines(), 0);
    }

    /** The worker, until nothing is open any more. */
    public function work(int $most = 60): void
    {
        for ($step = 0; $step < $most; $step++) {
            $job = $this->job();
            if ($job === null) {
                return;
            }
            app()->forgetScopedInstances();
            app(RunTask::class)->step($job->id);
            $this->clock->advance('1 second');
        }

        throw new LogicException('the tasks do not end');
    }

    public function step(): bool
    {
        app()->forgetScopedInstances();

        return app(RunTask::class)->step($this->job()->id ?? throw new LogicException('no task is open'));
    }

    public function job(): ?AiJob
    {
        return AiJob::query()->whereIn('status', ['queued', 'running'])->orderBy('id')->first();
    }

    /** What the service was asked for, in its order. @return list<array<string, mixed>> */
    public function wishes(string $kind): array
    {
        $wishes = array_map(static fn (array $call): mixed => json_decode($call['body'], true), array_filter($this->ai->calls, static fn (array $call): bool => $call['method'] === 'POST'));

        return array_values(array_filter($wishes, static fn (mixed $wish): bool => is_array($wish) && $wish['kind'] === $kind));
    }

    /** Every switch of the helper off. The settings let nothing stand that nobody sorts, so the sorting goes last. */
    public static function sortsNothing(): void
    {
        foreach (['general_info', 'doctor_finder', 'own_condition_to_duty_doctor', 'medicine_explainer', 'triage'] as $switch) {
            AiServiceFake::setting("helper.{$switch}", false);
        }
    }

    /** @return list<array{0: string, 1: string, 2: string|null}> [kind, state, code] of every task */
    public static function jobs(): array
    {
        return AiJob::query()->orderBy('created_at')->orderBy('id')->get()->map(static fn (AiJob $job): array => [$job->kind, $job->status, $job->error])->all();
    }

    public static function stored(): int
    {
        return AiChatMessage::query()->count();
    }
}
