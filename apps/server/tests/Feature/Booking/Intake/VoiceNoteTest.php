<?php

declare(strict_types=1);

use App\Core\Files\Encryption;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IntakeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * POST and DELETE P/bookings/{booking}/voice-note, and the signed address that plays it (plan-WP-12 decision 24): a person's own
 * voice about their health. Encrypted, for the patient's side and the doctor only, asked again at every play. Runs against the
 * test buckets; every object is removed afterwards.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'))->refresh();
});

afterEach(fn () => ApplyFixtures::forgetObjects());

function wp12a_c_recording(string $sound = 'chrome-aac.mp4'): UploadedFile
{
    return UploadedFile::fake()->createWithContent('Rahima fever.mp4', (string) file_get_contents(base_path("tests/Fixtures/Sound/{$sound}")));
}

function wp12a_c_say(User $user, Booking $booking, mixed $recording): TestResponse
{
    PeopleFixtures::web($user);

    return PeopleFixtures::form('post', IntakeFixtures::url($booking, 'voice-note'), ['recording' => $recording], IntakeFixtures::page($booking));
}

function wp12a_c_unsay(User $user, Booking $booking): TestResponse
{
    PeopleFixtures::web($user);

    return PeopleFixtures::form('delete', IntakeFixtures::url($booking, 'voice-note'), [], IntakeFixtures::page($booking));
}

function wp12a_c_link(VoiceNote $note): string
{
    return app(FileStore::class)->link(StoredFile::query()->findOrFail($note->file_id), 'app.bookings.voice-notes.show');
}

/** The files of the patient that are still there. The doctor of the fixtures has files too. */
function wp12a_c_liveFiles(): int
{
    return StoredFile::query()->where('owner_person_id', test()->person->id)->whereNull('deleted_at')->count();
}

it('keeps a recording encrypted, with the length the server read, and plays it', function (string $sound, string $mime, int $seconds): void {
    wp12a_c_say($this->user, $this->booking, wp12a_c_recording($sound))
        ->assertStatus(303)->assertRedirect(IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();

    $note = VoiceNote::query()->sole();
    $file = StoredFile::query()->findOrFail($note->file_id);
    $bytes = (string) file_get_contents(base_path("tests/Fixtures/Sound/{$sound}"));
    expect($note->booking_id)->toBe($this->booking->id)->and($note->duration_s)->toBe($seconds)
        ->and($note->created_at->equalTo($this->clock->now()))->toBeTrue()
        ->and([$file->encryption, $file->mime, $file->owner_person_id, $file->uploaded_by])->toBe([Encryption::Envelope, $mime, $this->person->id, $this->user->id])
        ->and($file->getRawOriginal('original_name_enc'))->toBeNull();

    $played = $this->get(wp12a_c_link($note))->assertOk()->assertHeader('Content-Type', $mime);
    expect($played->streamedContent())->toBe($bytes)->and($played->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'Chrome' => ['chrome-aac.mp4', 'audio/mp4', 2],
    'Safari and a file of a phone' => ['tone.m4a', 'audio/mp4', 2],
    'Firefox' => ['tone-opus.ogg', 'audio/ogg', 2],
    'plain AAC' => ['tone.aac', 'audio/aac', 2],
]);

it('puts a new recording in the place of the old one, and the old sound is gone', function (): void {
    wp12a_c_say($this->user, $this->booking, wp12a_c_recording());
    $old = VoiceNote::query()->sole();
    $oldLink = wp12a_c_link($old);
    wp12a_c_say($this->user, $this->booking, wp12a_c_recording('tone.m4a'))->assertSessionHasNoErrors();

    $new = VoiceNote::query()->sole();
    expect($new->id)->not->toBe($old->id)->and(wp12a_c_liveFiles())->toBe(1)
        ->and(StoredFile::query()->findOrFail($old->file_id)->deleted_at)->not->toBeNull();
    $this->get($oldLink)->assertNotFound();
});

it('takes the recording and its sound away, and a second press is no error', function (): void {
    wp12a_c_say($this->user, $this->booking, wp12a_c_recording());
    $link = wp12a_c_link(VoiceNote::query()->sole());

    foreach ([1, 2] as $press) {
        wp12a_c_unsay($this->user, $this->booking)->assertStatus(303)->assertRedirect(IntakeFixtures::page($this->booking))->assertSessionHasNoErrors();
    }
    expect(VoiceNote::query()->count())->toBe(0)->and(wp12a_c_liveFiles())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'voice_note.removed')->count())->toBe(1);
    $this->get($link)->assertNotFound();
});

it('refuses what is no short recording, in its own words, and keeps nothing', function (Closure $file, string $problem): void {
    $sent = $file();
    wp12a_c_say($this->user, $this->booking, $sent)->assertStatus(303)
        ->assertSessionHasErrors(['recording' => __("booking_errors.{$problem}")]);

    expect(VoiceNote::query()->count())->toBe(0)->and(StoredFile::query()->where('owner_person_id', $this->person->id)->count())->toBe(0);
})->with([
    'nothing' => [fn () => null, 'voice_not_sound'],
    'words' => [fn () => 'fever', 'voice_not_sound'],
    'two files' => [fn () => [wp12a_c_recording(), wp12a_c_recording()], 'voice_not_sound'],
    'an empty file' => [fn () => UploadedFile::fake()->createWithContent('a.mp4', ''), 'voice_not_sound'],
    'a picture that says it is sound' => [fn () => UploadedFile::fake()->image('a.jpg')->mimeType('audio/mp4'), 'voice_not_sound'],
    'a PDF' => [fn () => UploadedFile::fake()->createWithContent('a.m4a', "%PDF-1.7\n1 0 obj << >> endobj"), 'voice_not_sound'],
    'a page with a script' => [fn () => UploadedFile::fake()->createWithContent('a.ogg', '<script>alert(1)</script>'), 'voice_not_sound'],
    'a recording that is cut off' => [fn () => UploadedFile::fake()->createWithContent('a.mp4', substr((string) file_get_contents(base_path('tests/Fixtures/Sound/tone.m4a')), 0, 3000)), 'voice_not_sound'],
    'more than the limit' => [fn () => UploadedFile::fake()->createWithContent('a.aac', str_repeat("\xFF", 3 * 1048576 + 1)), 'voice_too_big'],
    'longer than the limit' => [function () {
        // 122.1 seconds: 5,724 frames of 1,024 samples at 48,000 a second.
        return UploadedFile::fake()->createWithContent('a.aac', str_repeat("\xFF\xF1\x4C\x80".chr(40 >> 3).chr(((40 & 7) << 5) | 0x1F)."\xFC".str_repeat("\x21", 33), 5724));
    }, 'voice_too_long'],
]);

it('forgives a recorder that stopped a little late, and stores no more than the limit', function (): void {
    app(SettingsService::class)->asSystem()->set('intake.voice_note.max_seconds', 30, SettingScope::global(), 'Half a minute in the test');
    $frame = "\xFF\xF1\x4C\x80".chr(40 >> 3).chr(((40 & 7) << 5) | 0x1F)."\xFC".str_repeat("\x21", 33);

    // 31.0 seconds
    wp12a_c_say($this->user, $this->booking, UploadedFile::fake()->createWithContent('a.aac', str_repeat($frame, 1453)))->assertSessionHasNoErrors();
    expect(VoiceNote::query()->sole()->duration_s)->toBe(30);
});

it('removes the file again when the note cannot be written', function (): void {
    DB::statement('ALTER TABLE voice_notes ADD CONSTRAINT wp12a_c_never CHECK (duration_s > 600)');

    expect(fn () => app(SaveVoiceNote::class)->handle($this->user, $this->person->id, $this->booking->id, wp12a_c_recording()))->toThrow(Exception::class)
        ->and(wp12a_c_liveFiles())->toBe(0);
});

it('writes neither the name of the file nor a word of the person into the audit log', function (): void {
    wp12a_c_say($this->user, $this->booking, wp12a_c_recording());
    wp12a_c_unsay($this->user, $this->booking);

    expect(IntakeFixtures::audited('%'))->toContain('voice_note.saved')->toContain('voice_note.removed')->not->toContain('Rahima')->not->toContain('fever');
});

describe('until when', function (): void {
    it('is closed when the consult begins and for a booking that is over', function (Closure $end): void {
        wp12a_c_say($this->user, $this->booking, wp12a_c_recording())->assertSessionHasNoErrors();
        $end($this);

        wp12a_c_say($this->user, $this->booking, wp12a_c_recording('tone.m4a'))->assertSessionHasErrors(['recording' => __('booking_errors.intake_closed')]);
        wp12a_c_unsay($this->user, $this->booking)->assertSessionHasErrors(['recording' => __('booking_errors.intake_closed')]);
        expect(VoiceNote::query()->count())->toBe(1)->and(wp12a_c_liveFiles())->toBe(1);
    })->with([
        'the start' => [fn ($test) => $test->clock->set($test->booking->scheduled_start)],
        'cancelled' => [fn ($test) => IntakeFixtures::put($test->booking, 'cancelled')],
    ]);
});

describe('who', function (): void {
    beforeEach(function (): void {
        wp12a_c_say($this->user, $this->booking, wp12a_c_recording());
        $this->note = VoiceNote::query()->sole();
        IntakeFixtures::put($this->booking, 'confirmed');
    });

    it('lets a caregiver who may book record, hear and remove it, and tells the person who heard it', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        PeopleFixtures::web($caregiver);
        $this->get(wp12a_c_link($this->note))->assertOk();
        PeopleFixtures::web($this->user);
        $this->get(wp12a_c_link($this->note))->assertOk();

        $heard = DB::table('access_logs')->where('subject_type', 'voice_notes')->get();
        expect($heard)->toHaveCount(1)->and($heard[0]->user_id)->toBe($caregiver->id)->and($heard[0]->basis)->toBe('acting_for');

        wp12a_c_say($caregiver, $this->booking, wp12a_c_recording('tone.m4a'))->assertSessionHasNoErrors();
        wp12a_c_unsay($caregiver, $this->booking)->assertSessionHasNoErrors();
        expect(VoiceNote::query()->count())->toBe(0);
    });

    it('answers everybody else, and a hidden booking, exactly as an id that does not exist', function (Closure $who): void {
        $viewer = $who($this->person, $this->booking);
        $ask = function (string $method, string $id) use ($viewer): array {
            PeopleFixtures::web($viewer);
            $data = $method === 'post' ? ['recording' => wp12a_c_recording()] : [];

            return IntakeFixtures::asSent(PeopleFixtures::form($method, "/app/people/{$this->person->id}/bookings/{$id}/voice-note", $data), $id);
        };
        foreach (['post', 'delete'] as $method) {
            $asked = $ask($method, $this->booking->id);
            expect($asked[0])->toBe(404)->and($asked)->toBe($ask($method, (string) Str::uuid7()));
        }

        $play = function (string $fileId) use ($viewer): array {
            PeopleFixtures::web($viewer);

            $no = PeopleFixtures::visit(URL::temporarySignedRoute('app.bookings.voice-notes.show', now()->addMinutes(5), ['file' => $fileId]));
            // The page says which address was asked: the id and the signature are the client's own.
            $page = str_replace($fileId, '<id>', (string) json_encode($no->viewData('page')));

            return [$no->status(), preg_replace('/signature=[0-9a-f]+/', 'signature=', $page)];
        };
        $played = $play($this->note->file_id);
        expect($played[0])->toBe(404)->and($played)->toBe($play((string) Str::uuid7()))
            ->and(DB::table('access_logs')->where('subject_type', 'voice_notes')->count())->toBe(0)
            ->and(VoiceNote::query()->count())->toBe(1);
    })->with([
        'a stranger' => [fn () => PeopleFixtures::patient('Karim Uddin')[0]],
        'a caregiver without the right to book' => [fn ($person): User => BookingFixtures::caregiver($person, ['act_for'])],
        'somebody who only reads' => [fn ($person): User => IntakeFixtures::reader($person)],
        'a caregiver it is hidden from' => [function ($person, $booking): User {
            $caregiver = BookingFixtures::caregiver($person, ['bookings']);
            IntakeFixtures::hide($booking, $caregiver);

            return $caregiver;
        }],
    ]);

    it('tells a caregiver with an older agreement why, and plays nothing', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings'], 1);

        wp12a_c_say($caregiver, $this->booking, wp12a_c_recording())->assertSessionHasErrors(['recording' => __('booking_errors.form_not_agreed')]);
        wp12a_c_unsay($caregiver, $this->booking)->assertSessionHasErrors(['recording' => __('booking_errors.form_not_agreed')]);
        PeopleFixtures::web($caregiver);
        $this->getJson(wp12a_c_link($this->note))->assertStatus(409)->assertJsonPath('code', 'form_not_agreed');
        expect(VoiceNote::query()->sole()->id)->toBe($this->note->id);
    });

    it('plays only behind its own signed link, and only while that lives', function (): void {
        $link = wp12a_c_link($this->note);
        PeopleFixtures::web($this->user);
        $this->get("/app/bookings/voice-notes/{$this->note->file_id}")->assertForbidden();
        $this->get($link.'0')->assertForbidden();

        $this->clock->set($this->clock->now()->addMinutes(app(SettingsService::class)->int('files.url_minutes'))->addSecond());
        $this->get($link)->assertForbidden();
    });
});
