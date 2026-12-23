<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Fixtures of the data-rights tests (WP-08 group D1). A class, not Pest helper functions, so every test file of the
 * group can use them without two files declaring the same global function.
 */
final class RightsFixtures
{
    /**
     * A holder with one dependant.
     *
     * @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person}
     */
    public static function family(string $holderName = 'Karim Ali', string $childName = 'Tuni'): array
    {
        [$user, $holder] = PeopleFixtures::patient($holderName);
        $group = PeopleFixtures::group($holder, max: 5);
        $child = PeopleFixtures::dependant($group, $childName);

        return [$user, $holder, $group, $child];
    }

    /** A caregiver of $person with every scope a link can give. */
    public static function caregiver(Person $person, string $name = 'Nasrin Akter'): User
    {
        [$caregiver, $own] = PeopleFixtures::patient($name);
        $link = CaregiverLink::factory()->active()->create([
            'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $person->user_id ?? $caregiver->id,
        ]);
        foreach (['profile', 'bookings', 'consults', 'prescriptions', 'vault_all', 'payments', 'act_for'] as $scope) {
            AccessGrant::factory()->create([
                'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $caregiver->id, 'scope' => $scope, 'source' => 'caregiver_link',
                'caregiver_link_id' => $link->id, 'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $person->user_id ?? $caregiver->id,
            ]);
        }
        PeopleFixtures::sync($own);

        return $caregiver;
    }

    /** Removes a dependant through the family page, as the signed-in manager (decision 13). */
    public static function remove(User $manager, FamilyGroup $group, Person $child): void
    {
        PeopleFixtures::web($manager, stepUp: true);
        PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertStatus(303)->assertSessionHasNoErrors();
    }

    /**
     * The headers of an app call that makes something (an IDEM route): the sign-in of $user and a new Idempotency-Key.
     *
     * @return array<string, string>
     */
    public static function making(User $user, bool $stepUp = false): array
    {
        return [...PeopleFixtures::app($user, $stepUp), 'Idempotency-Key' => (string) Str::uuid()];
    }

    /** Every audit row of this action as one text (the hashes and the plain fields), to show a word is not in it. */
    public static function auditText(string $action): string
    {
        return (string) DB::table('audit_logs')->where('action', $action)->selectRaw("coalesce(string_agg(row_to_json(audit_logs)::text, ' '), '') AS line")->value('line');
    }

    /**
     * The files of an export's zip, read back through FileStore (decrypted), by name.
     *
     * @return array<string, string>
     */
    public static function zip(string $fileId): array
    {
        return self::unzip(app(FileStore::class)->read(StoredFile::query()->findOrFail($fileId)));
    }

    /** What S3 really holds for a file (ciphertext for an export). */
    public static function rawObject(string $fileId): ?string
    {
        $file = StoredFile::query()->findOrFail($fileId);
        $bucket = Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));

        return $bucket->exists($file->object_key) ? $bucket->get($file->object_key) : null;
    }

    /** afterEach of a test that wrote files: removes every object this test's rows name from the test buckets. */
    public static function cleanFiles(): void
    {
        foreach (StoredFile::query()->get() as $file) {
            Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'))->delete($file->object_key);
        }
    }

    /** Asks for an export of $person as $user through the page (with a step-up). @return array{0: DataRightsRequest, 1: ExportJob} the newest of both */
    public static function export(User $user, Person $person): array
    {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::form('post', "/app/people/{$person->id}/data-requests", ['type' => 'export'], '/app/account/data-rights')->assertStatus(303)->assertSessionHasNoErrors();
        $request = DataRightsRequest::query()->where('person_id', $person->id)->where('type', 'export')->latest('id')->firstOrFail();

        return [$request, ExportJob::query()->findOrFail($request->export_job_id)];
    }

    /** The files of a zip given as bytes, by name. @return array<string, string> */
    public static function unzip(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'd1-export-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            unlink($path);
            throw new RuntimeException('the export is not a zip');
        }
        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();
        unlink($path);
        ksort($files);

        return $files;
    }

    /** Signs $staff in on the admin panel, after whoever was signed in before. */
    public static function panel(User $staff, bool $stepUp = false): void
    {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        AccessFixtures::signIn($staff, $stepUp);
    }
}
