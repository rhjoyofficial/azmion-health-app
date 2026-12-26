<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Foundation\SignIn\Surface;
use Database\Seeders\Booking\IntakeTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The form and the recording in the app (plan-WP-12, route table): the same rules as on the website, by the token. The app of the
 * doctor reads what the doctor of the booking may read, and writes nothing.
 */

const WP12A_C_FORM = '/bookings/{booking}/intake';

const WP12A_C_NOTES = '/bookings/{booking}/voice-notes';

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    (new IntakeTemplateSeeder)->run();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->refresh();
    $this->form = "/bookings/{$this->booking->id}/intake";
    $this->notes = "/bookings/{$this->booking->id}/voice-notes";
    $this->tokens = [];
});

afterEach(fn () => ApplyFixtures::forgetObjects());

function wp12a_c_app(User $user, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    // The token first: making it asks who is signed in, and that answer would stay for the request.
    $tokens = test()->tokens;
    $tokens[$user->id] ??= PeopleFixtures::app($user);
    test()->tokens = $tokens;
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();

    return test()->json($method, "/api/v1{$path}", $data, [...$tokens[$user->id], ...$headers]);
}

/** The app of the doctor of the booking. */
function wp12a_c_doctorApp(string $doctorId): User
{
    $user = FlowsFixtures::login(['DOC'], method: 'totp');
    DB::table('doctors')->where('id', $doctorId)->update(['user_id' => $user->id]);
    [$token] = FlowsFixtures::appToken($user, Surface::DoctorApp);
    test()->tokens = [...test()->tokens, $user->id => ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en']];

    return $user;
}

/** @return list<array{question: string, answer: string}> */
function wp12a_c_answers(string $problem = IntakeFixtures::PROBLEM): array
{
    return [['question' => 'problem', 'answer' => $problem], ['question' => 'since', 'answer' => 'days']];
}

function wp12a_c_file(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('voice.mp4', (string) file_get_contents(base_path('tests/Fixtures/Sound/tone.m4a')));
}

it('reads, saves and reads again, with the version in the header', function (): void {
    $empty = wp12a_c_app($this->user, 'GET', $this->form)->assertOk()->assertHeader('ETag', 'W/"0"');
    OpenApiAnswer::assertMatches(WP12A_C_FORM, 'get', $empty);
    expect(BookingPagesContract::typeMismatches('ApiIntake', $empty->json('data')))->toBe([])->and($empty->json('data.editable'))->toBeTrue();

    $saved = wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertOk();
    OpenApiAnswer::assertMatches(WP12A_C_FORM, 'put', $saved);
    expect($saved->json('data.answers'))->toBe(wp12a_c_answers())->and($saved->headers->get('ETag'))->not->toBe('W/"0"')
        ->and($saved->headers->get('Cache-Control'))->toContain('no-store');

    $read = wp12a_c_app($this->user, 'GET', $this->form)->assertOk();
    expect($read->json())->toBe($saved->json())->and($read->headers->get('ETag'))->toBe($saved->headers->get('ETag'));
});

it('asks for the version, and tells the second of two phones', function (): void {
    wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()])->assertStatus(428)->assertJsonPath('code', 'precondition_required');
    wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertOk();

    $late = wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers('the second phone')], ['If-Match' => 'W/"0"'])->assertStatus(412);
    OpenApiAnswer::assertMatches(WP12A_C_FORM, 'put', $late);
    expect($late->json('code'))->toBe('stale_write')->and(IntakeFixtures::stored($this->booking)['problem'])->toBe(IntakeFixtures::PROBLEM);
    // The first answer was lost and the phone sends the same again.
    wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertOk();
});

it('names the question of a refusal and never what was typed', function (array $answers, string $field): void {
    $no = wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => $answers], ['If-Match' => 'W/"0"'])->assertStatus(422);

    OpenApiAnswer::assertMatches(WP12A_C_FORM, 'put', $no);
    expect(array_keys($no->json('errors')))->toBe([$field])->and($no->getContent())->not->toContain('SECRET')
        ->and(IntakeForm::query()->count())->toBe(0);
})->with([
    'nothing about the problem' => [[['question' => 'since', 'answer' => 'days']], 'answers.problem'],
    'a choice that is not there' => [[['question' => 'problem', 'answer' => 'fever'], ['question' => 'since', 'answer' => 'SECRET']], 'answers.since'],
    'a question that is not there' => [[['question' => 'problem', 'answer' => 'fever'], ['question' => 'SECRET', 'answer' => 'x']], 'answers'],
]);

it('refuses a list that is none, and one question twice', function (mixed $answers): void {
    $no = wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => $answers], ['If-Match' => 'W/"0"'])->assertStatus(422);
    expect($no->getContent())->not->toContain('SECRET')->and(IntakeForm::query()->count())->toBe(0);
})->with([
    'a map' => [['problem' => 'SECRET']],
    'a text' => ['SECRET'],
    'twice' => [[['question' => 'problem', 'answer' => 'SECRET 1'], ['question' => 'problem', 'answer' => 'SECRET 2']]],
    'a list in an answer' => [[['question' => 'problem', 'answer' => ['SECRET']]]],
]);

it('closes at the start of the consult', function (): void {
    $this->clock->set($this->booking->scheduled_start);
    wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertStatus(409)->assertJsonPath('code', 'intake_closed');
    expect(wp12a_c_app($this->user, 'GET', $this->form)->assertOk()->json('data.editable'))->toBeFalse();
});

it('takes a recording, names it and plays it with the token alone', function (): void {
    $kept = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => wp12a_c_file()])->assertCreated();
    $note = VoiceNote::query()->sole();
    OpenApiAnswer::assertMatches(WP12A_C_NOTES, 'post', $kept);
    expect(BookingPagesContract::typeMismatches('ApiVoiceNote', $kept->json('data')))->toBe([])
        ->and($kept->json('data.url'))->toBe("/api/v1{$this->notes}/{$note->id}/sound");

    $read = wp12a_c_app($this->user, 'GET', "{$this->notes}/{$note->id}")->assertOk();
    OpenApiAnswer::assertMatches(WP12A_C_NOTES.'/{note}', 'get', $read);
    expect($read->json())->toBe($kept->json())
        ->and(wp12a_c_app($this->user, 'GET', $this->form)->json('data.voice_note'))->toBe($kept->json('data'));

    $sound = wp12a_c_app($this->user, 'GET', "{$this->notes}/{$note->id}/sound")->assertOk()->assertHeader('Content-Type', 'audio/mp4');
    expect($sound->streamedContent())->toBe((string) file_get_contents(base_path('tests/Fixtures/Sound/tone.m4a')))
        ->and($sound->headers->get('Cache-Control'))->toContain('no-store');
});

it('says in the words of the recording what is wrong with it', function (): void {
    $no = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => UploadedFile::fake()->createWithContent('a.mp4', 'no sound')])->assertStatus(422);
    OpenApiAnswer::assertMatches(WP12A_C_NOTES, 'post', $no);
    expect($no->json('code'))->toBe('voice_not_sound')->and(array_keys($no->json('errors')))->toBe(['recording']);
});

it('answers everybody else, and a hidden booking, exactly as an id that does not exist', function (Closure $who): void {
    $noteId = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => wp12a_c_file()])->json('data.id');
    IntakeFixtures::put($this->booking, 'confirmed');
    $viewer = $who($this->person, $this->booking);
    $calls = [
        ['GET', 'intake'], ['PUT', 'intake'], ['POST', 'voice-notes'], ['GET', "voice-notes/{$noteId}"], ['GET', "voice-notes/{$noteId}/sound"],
    ];
    foreach ($calls as [$method, $what]) {
        $ask = function (string $id) use ($viewer, $method, $what): array {
            $data = match ($what) {
                'intake' => ['answers' => wp12a_c_answers()],
                'voice-notes' => ['recording' => wp12a_c_file()],
                default => [],
            };

            return IntakeFixtures::asSent(wp12a_c_app($viewer, $method, "/bookings/{$id}/{$what}", $data, $method === 'PUT' ? ['If-Match' => 'W/"0"'] : []), $id);
        };
        $asked = $ask($this->booking->id);
        expect($asked[0])->toBe(404, "{$method} {$what}")->and($asked)->toBe($ask((string) Str::uuid7()));
    }
    expect(VoiceNote::query()->sole()->id)->toBe($noteId)->and(IntakeForm::query()->count())->toBe(0);
})->with([
    'a stranger' => [fn () => BookingFixtures::signedUp()[0]],
    'a caregiver without the right to book' => [fn ($person): User => BookingFixtures::caregiver($person, ['act_for'])],
    'somebody who only reads' => [fn ($person): User => IntakeFixtures::reader($person)],
    'a caregiver it is hidden from' => [function ($person, $booking): User {
        $caregiver = BookingFixtures::caregiver($person, ['bookings']);
        IntakeFixtures::hide($booking, $caregiver);

        return $caregiver;
    }],
]);

it('does not play the recording of another booking', function (): void {
    $noteId = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => wp12a_c_file()])->json('data.id');
    $other = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));

    wp12a_c_app($this->user, 'GET', "/bookings/{$other->id}/voice-notes/{$noteId}/sound")->assertNotFound();
    wp12a_c_app($this->user, 'GET', "/bookings/{$other->id}/voice-notes/{$noteId}")->assertNotFound();
});

it('writes down that a caregiver read it and heard it, and not that the person did', function (): void {
    wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertOk();
    $noteId = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => wp12a_c_file()])->json('data.id');
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    foreach ([$this->user, $caregiver] as $viewer) {
        wp12a_c_app($viewer, 'GET', $this->form)->assertOk();
        wp12a_c_app($viewer, 'GET', "{$this->notes}/{$noteId}/sound")->assertOk();
    }

    expect(DB::table('access_logs')->where('person_id', $this->person->id)->get(['user_id', 'role', 'basis'])->map(fn (object $line): array => (array) $line)->all())
        ->toBe(array_fill(0, 2, ['user_id' => $caregiver->id, 'role' => 'CG', 'basis' => 'acting_for']));
});

it('tells a caregiver with an older agreement why', function (): void {
    $old = BookingFixtures::caregiver($this->person, ['bookings'], 1);
    foreach ([['GET', $this->form, []], ['PUT', $this->form, ['answers' => wp12a_c_answers()]], ['POST', $this->notes, ['recording' => wp12a_c_file()]]] as [$method, $path, $data]) {
        wp12a_c_app($old, $method, $path, $data, ['If-Match' => 'W/"0"'])->assertStatus(409)->assertJsonPath('code', 'form_not_agreed');
    }
    expect(IntakeForm::query()->count() + VoiceNote::query()->count())->toBe(0);
});

describe('the app of the doctor', function (): void {
    beforeEach(function (): void {
        wp12a_c_app($this->user, 'PUT', $this->form, ['answers' => wp12a_c_answers()], ['If-Match' => 'W/"0"'])->assertOk();
        $this->noteId = wp12a_c_app($this->user, 'POST', $this->notes, ['recording' => wp12a_c_file()])->json('data.id');
        $this->doctorUser = wp12a_c_doctorApp($this->doctor);
    });

    it('reads and hears it once the booking is confirmed, and the person sees that', function (): void {
        wp12a_c_app($this->doctorUser, 'GET', $this->form)->assertNotFound();
        IntakeFixtures::put($this->booking, 'confirmed');

        $read = wp12a_c_app($this->doctorUser, 'GET', $this->form)->assertOk();
        expect($read->json('data.answers'))->toBe(wp12a_c_answers())->and($read->json('data.editable'))->toBeFalse();
        wp12a_c_app($this->doctorUser, 'GET', "{$this->notes}/{$this->noteId}/sound")->assertOk();

        expect(DB::table('access_logs')->where('user_id', $this->doctorUser->id)->get(['role', 'basis'])->map(fn (object $line): string => "{$line->role} {$line->basis}")->all())
            ->toBe(['DOC consult', 'DOC consult']);
    });

    it('is closed to another doctor and after a cancel', function (): void {
        IntakeFixtures::put($this->booking, 'confirmed');
        $other = wp12a_c_doctorApp(CalendarFixtures::doctor());
        wp12a_c_app($other, 'GET', $this->form)->assertNotFound();
        wp12a_c_app($other, 'GET', "{$this->notes}/{$this->noteId}/sound")->assertNotFound();

        IntakeFixtures::put($this->booking, 'cancelled');
        wp12a_c_app($this->doctorUser, 'GET', $this->form)->assertNotFound();
        wp12a_c_app($this->doctorUser, 'GET', "{$this->notes}/{$this->noteId}/sound")->assertNotFound();
    });

    it('is closed sixteen days after a start that nobody closed', function (int $days, int $status): void {
        IntakeFixtures::put($this->booking, 'confirmed');
        test()->clock->set($this->booking->refresh()->scheduled_start->addDays($days));
        $doctor = wp12a_c_doctorApp($this->doctor);

        foreach (["/bookings/{$this->booking->id}", $this->form, "{$this->notes}/{$this->noteId}/sound"] as $path) {
            wp12a_c_app($doctor, 'GET', $path)->assertStatus($status);
        }
    })->with([[14, 200], [16, 404]]);

    it('is closed from the moment the doctor is suspended: the booking, the form and the recording', function (): void {
        IntakeFixtures::put($this->booking, 'confirmed');
        wp12a_c_app($this->doctorUser, 'GET', "/bookings/{$this->booking->id}")->assertOk();
        DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
        $before = DB::table('access_logs')->count();

        foreach (["/bookings/{$this->booking->id}", $this->form, "{$this->notes}/{$this->noteId}", "{$this->notes}/{$this->noteId}/sound"] as $path) {
            wp12a_c_app($this->doctorUser, 'GET', $path)->assertNotFound();
        }
        expect(DB::table('access_logs')->count())->toBe($before);
    });
});
