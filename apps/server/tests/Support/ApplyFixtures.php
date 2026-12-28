<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fixtures of WP-11 group A (a doctor applies, sends documents, changes the own profile). A class, not Pest helper
 * functions, so every test file can use them without two files declaring the same global function (CLAUDE.md trap).
 */
final class ApplyFixtures
{
    public const string FORM = '/console/application';

    /** The shared props of every page (SharedPropsTest pins that set). */
    private const array SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    public static function boot(): TestClock
    {
        return AccessFixtures::boot();
    }

    /**
     * A doctor login with NO role, as the sign-up leaves it, with its application.
     *
     * @param  array<string, mixed>  $values
     */
    public static function applicant(string $status = 'draft', array $values = []): Doctor
    {
        return Doctor::factory()->create([
            'user_id' => FactorsFixtures::user([], kind: 'doctor')->id, 'status' => $status, 'is_bookable' => false, ...$values,
        ]);
    }

    /**
     * A doctor after the approval, with the role.
     *
     * @param  array<string, mixed>  $values
     */
    public static function doctor(string $status = 'approved', array $values = []): Doctor
    {
        return Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC'], kind: 'doctor')->id, 'status' => $status, ...$values]);
    }

    /** Signed in on the console through a real web device session. */
    public static function signIn(Doctor|User $who, Surface $surface = Surface::Console): User
    {
        $user = $who instanceof Doctor ? $who->user : $who;
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface));

        return $user;
    }

    /** @return TestResponse<Response> the page as JSON, so no built script is needed */
    public static function page(string $url): TestResponse
    {
        $response = test()->withHeaders(SettingsFixtures::inertia())->get($url);
        test()->flushHeaders();

        return $response;
    }

    /**
     * The page's own props, once they fit the contract (resources/js/types/doctors-pages.d.ts).
     *
     * @return array<string, mixed>
     */
    public static function props(string $url, string $component): array
    {
        $response = self::page($url)->assertOk();
        expect($response->json('component'))->toBe($component);
        $shared = array_filter(self::SHARED, fn (string $key): bool => ! DoctorsPagesContract::declares($component, $key));
        $own = array_diff_key((array) $response->json('props'), array_flip($shared));
        expect(DoctorsPagesContract::mismatches($component, $own))->toBe([], "{$url} ({$component})");

        return $own;
    }

    /**
     * What an Inertia form sends, and the answer.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public static function send(string $method, string $url, array $data = [], array $headers = [], string $from = self::FORM): TestResponse
    {
        $response = test()->withHeaders([...SettingsFixtures::inertia(url($from)), ...$headers])->{strtolower($method)}($url, $data);
        test()->flushHeaders();

        return $response;
    }

    /**
     * The words the answer puts on each field.
     *
     * @return array<string, string>
     */
    public static function errors(): array
    {
        $bag = session('errors');
        // A saved session holds plain arrays (config/session.php, 'json'); the next request makes the bag of them again.
        $lines = match (true) {
            $bag === null => [],
            is_array($bag) => (array) ($bag['default']['messages'] ?? []),
            default => $bag->getBag('default')->toArray(),
        };

        return array_map(fn (array $words): string => (string) $words[0], $lines);
    }

    /** Every line of the log with this action, as text to search in (a binary column comes as a stream, so json_encode alone fails). */
    public static function logText(string $action): string
    {
        $rows = array_map(
            fn (object $row): array => array_map(fn (mixed $value): mixed => is_resource($value) ? bin2hex((string) stream_get_contents($value)) : $value, (array) $row),
            AccessFixtures::audits($action),
        );

        return json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The words of a problem code of this group, in the language of the test. */
    public static function words(string $code): string
    {
        return __("doctors.problem.{$code}");
    }

    public static function speciality(Doctor $doctor, bool $isGp = true): Speciality
    {
        $speciality = Speciality::factory()->create(['is_gp' => $isGp]);
        DoctorSpeciality::factory()->create(['doctor_id' => $doctor->id, 'speciality_id' => $speciality->id, 'is_primary' => true]);

        return $speciality;
    }

    /** @param  array<string, mixed>  $values  a document without an object in storage */
    public static function paper(Doctor $doctor, string $type = 'degree_certificate', string $status = 'pending', array $values = []): DoctorCredential
    {
        $paper = DoctorCredential::factory()->create(['doctor_id' => $doctor->id, 'type' => $type, 'number' => null, 'status' => $status, ...$values]);
        DoctorCredentialFile::factory()->create(['credential_id' => $paper->id, 'file_id' => $paper->file_id, 'sort' => 1]);

        return $paper;
    }

    /** Everything the last step asks for: the primary speciality and each document that must be there. */
    public static function complete(Doctor $doctor): void
    {
        self::speciality($doctor);
        foreach (DoctorDocumentType::query()->where('is_required', true)->where('required_when', DoctorDocumentType::ALWAYS)->pluck('code') as $code) {
            self::paper($doctor, $code);
        }
    }

    /** The last step of the form. @return TestResponse<\Symfony\Component\HttpFoundation\Response> */
    public static function submit(int $version = 1, bool $consent = true, ?string $key = null): TestResponse
    {
        return self::send('POST', '/console/application/submit', ['consent' => $consent, 'consent_version' => $version],
            ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /** The texts of these notices, unless the seeder has them by now. */
    public static function templates(string ...$keys): void
    {
        foreach ($keys as $key) {
            foreach (['bn', 'en'] as $locale) {
                DB::table('notification_templates')->insertOrIgnore([
                    'key' => $key, 'channel' => 'in_app', 'locale' => $locale, 'version' => 1, 'status' => 'published',
                    'title' => 'Sample title', 'body' => 'Sample body', 'edited_by' => NotificationTemplate::SEEDED_BY,
                ]);
            }
        }
    }

    /** What a rejection writes: the history row, and the review with the words to the doctor. */
    public static function reviewed(Doctor $doctor, string $decision, string $at, string $reason): void
    {
        $reviewer = AccessFixtures::staff(['ML']);
        DB::table('doctor_approval_reviews')->insert([
            'id' => (string) Str::uuid7(), 'doctor_id' => $doctor->id, 'reviewer_id' => $reviewer->id,
            'checklist' => '{"bmdc_checked": {"checked": true, "note": "PRIVATE-CHECKLIST-NOTE"}}',
            'decision' => $decision, 'reason' => $reason, 'decided_at' => $at,
        ]);
        if ($decision === 'reject') {
            DB::table('doctor_status_history')->insert([
                'doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'rejected', 'changed_by' => $reviewer->id, 'changed_at' => $at,
            ]);
        }
    }

    /** A picture with noise in it, so it is a real one and not a flat colour. */
    public static function picture(int $width = 800, int $height = 700, string $format = 'jpeg', int $seed = 1): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand($seed);
        for ($i = 0; $i < 60; $i++) {
            imagefilledrectangle($image, mt_rand(0, $width), mt_rand(0, $height), mt_rand(0, $width), mt_rand(0, $height),
                (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        ob_start();
        $format === 'png' ? imagepng($image) : imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    /** A JPEG that carries a camera's EXIF block with $secret in it. */
    public static function pictureWithExif(string $secret): string
    {
        $tiff = "II*\0\x08\0\0\0\x01\0".pack('vvVV', 0x010E, 2, strlen($secret) + 1, 26)."\0\0\0\0{$secret}\0";
        $block = "Exif\0\0{$tiff}";
        $jpeg = self::picture();

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($block) + 2).$block.substr($jpeg, 2);
    }

    /** What an iPhone sends when it is not asked for JPEG. */
    public static function heic(): string
    {
        return "\0\0\0\x18ftypheic\0\0\0\0mif1heic".str_repeat("\0", 200);
    }

    public static function pdf(): string
    {
        return HostilePdf::onePage()->end();
    }

    public static function upload(string $bytes, string $name = 'scan.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /** A stored file with its object, uploaded by the doctor. */
    public static function stored(Doctor $doctor, ObjectPath $path, string $bytes, string $mime): StoredFile
    {
        return app(FileStore::class)->storeGenerated($path, $bytes, $mime, createdBy: $doctor->user_id);
    }

    public static function objectExists(StoredFile $file): bool
    {
        return self::disk($file)->exists($file->object_key);
    }

    /** What is in the file, deciphered: an object in the vault is stored in cipher. */
    public static function objectBytes(StoredFile $file): string
    {
        return app(FileStore::class)->read($file);
    }

    /** Takes every object of this test out of the test buckets. */
    public static function forgetObjects(): void
    {
        foreach (StoredFile::query()->get() as $file) {
            self::disk($file)->delete($file->object_key);
        }
    }

    private static function disk(StoredFile $file): Filesystem
    {
        return Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
    }
}
