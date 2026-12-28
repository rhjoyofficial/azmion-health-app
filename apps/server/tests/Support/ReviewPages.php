<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Pest\Support\HigherOrderTapProxy;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The review pages of WP-11 group B over HTTP: an Inertia visit whose props keep the contract, a save, a real file. */
final class ReviewPages
{
    public const string PNG = "\x89PNG\r\n\x1A\nwp11b-picture-bytes";

    public const string PDF = "%PDF-1.7\n%wp11b\n%%EOF\n";

    private const array SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    /** @return array<string, mixed> the props of the page itself, checked against `doctors-pages.d.ts`; the answer is never stored */
    public static function open(TestCase|HigherOrderTapProxy $test, string $url, string $component): array
    {
        $response = self::visit($test, $url)->assertOk();
        $own = array_filter($response->json('props'), fn (string $key): bool => ! in_array($key, self::SHARED, true) || DoctorsPagesContract::declares($component, $key), ARRAY_FILTER_USE_KEY);

        expect($response->json('component'))->toBe($component)
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
            ->and(DoctorsPagesContract::mismatches($component, $own))->toBe([]);

        return $own;
    }

    /** @return TestResponse<Response> */
    public static function visit(TestCase|HigherOrderTapProxy $test, string $url): TestResponse
    {
        $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
        $test->flushHeaders();

        return $response;
    }

    /**
     * A form of the page, sent as the browser sends it.
     *
     * @param  array<string, mixed>  $input
     * @return TestResponse<Response>
     */
    public static function send(TestCase|HigherOrderTapProxy $test, string $method, string $url, array $input): TestResponse
    {
        $response = $test->withHeaders(SettingsFixtures::inertia('http://localhost/admin/start'))->json($method, $url, $input, ['Accept' => 'text/html']);
        $test->flushHeaders();

        return $response;
    }

    /** One stored page of a document, with real bytes behind it. */
    public static function file(DoctorCredential $paper, string $content = self::PNG, string $mime = 'image/png', int $sort = 1, ?int $pages = null): StoredFile
    {
        $file = app(FileStore::class)->storeGenerated(ObjectPath::doctorCredential($paper->doctor_id), $content, $mime);
        $file->forceFill(['original_name_enc' => 'MARKER-FILE-NAME.pdf'])->save();
        DoctorCredentialFile::query()->where('credential_id', $paper->id)->where('sort', $sort)->delete();
        DoctorCredentialFile::factory()->create(['credential_id' => $paper->id, 'file_id' => $file->id, 'sort' => $sort, 'page_count' => $pages]);
        if ($sort === 1) {
            DB::table('doctor_credentials')->where('id', $paper->id)->update(['file_id' => $file->id]);
        }

        return $file->refresh();
    }

    /** Every object of the test bucket goes again. */
    public static function sweep(): void
    {
        foreach (StoredFile::query()->get() as $file) {
            Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => false] + config('filesystems.disks.s3'))->delete($file->object_key);
        }
    }

    /** The staff login has the same phone number as the doctor: one person with two logins. */
    public static function samePerson(User $staff, Doctor $doctor): void
    {
        DB::update('UPDATE users SET phone_enc = d.phone_enc, phone_hash = d.phone_hash FROM users d WHERE users.id = ? AND d.id = ?', [$staff->id, $doctor->user_id]);
    }

    /** @param  array<string, mixed>  $row */
    public static function row(array $rows, string $name): ?array
    {
        return collect($rows)->firstWhere('doctorName', $name) ?? collect($rows)->firstWhere('name', $name);
    }
}
