<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Notify\Models\Notification;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** What the share tests of the vault do on the website, on the console and in the two apps (WP-18a, shares). */
final class ShareFixtures
{
    /** As VaultFixtures::boot(). The React pages of the shares are built by another group: here their props are what counts. */
    public static function boot(): TestClock
    {
        test()->withoutVite();

        return VaultFixtures::boot();
    }

    /** The address of "My shares" of this person, or of something below it. */
    public static function url(Person $person, string $below = ''): string
    {
        return "/app/people/{$person->id}/vault/shares{$below}";
    }

    /** A form of the website, sent by $user as the page does. @param array<string, mixed> $data */
    public static function send(User $user, string $method, string $url, array $data = []): TestResponse
    {
        PeopleFixtures::web($user);

        return PeopleFixtures::form($method, $url, $data, '/app/account');
    }

    /** Shares these papers with this doctor from the website. @param list<string> $itemIds @param array<string, mixed> $end */
    public static function share(User $user, Person $person, array $itemIds, string $doctorId, array $end = ['hours' => 24]): TestResponse
    {
        return self::send($user, 'post', self::url($person), ['item_ids' => $itemIds, 'doctor_id' => $doctorId, ...$end]);
    }

    /** A page of the website that opens. @return array{0: string, 1: array<string, mixed>} */
    public static function page(User $user, string $url): array
    {
        PeopleFixtures::web($user);

        return PeopleFixtures::page($url);
    }

    /** What the console answers this login, as a new request. */
    public static function console(User $user, string $url): TestResponse
    {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console))->get($url);
    }

    /** The props of a console page that opens, without the shared ones. @return array<string, mixed> */
    public static function consoleProps(User $user, string $url): array
    {
        $props = json_decode((string) json_encode(self::console($user, $url)->assertOk()->viewData('page')), true)['props'];

        return array_intersect_key($props, array_flip(['people', 'mayRead', 'personName', 'items', 'kind', 'title', 'occurredOn', 'pages', 'linkMinutes', 'backUrl']));
    }

    /** What the patient app answers. @param array<string, mixed> $data */
    public static function app(User $user, string $method, string $path, array $data = [], ?string $key = null): TestResponse
    {
        return PeopleFixtures::api($method, '/api/v1'.$path, $data, PeopleFixtures::app($user) + ['Idempotency-Key' => $key ?? (string) Str::uuid7()]);
    }

    /** What the doctor app answers. */
    public static function doctorApp(User $doctor, string $path): TestResponse
    {
        app('auth')->forgetGuards();
        [$token] = FlowsFixtures::appToken($doctor, Surface::DoctorApp);

        return PeopleFixtures::api('GET', str_starts_with($path, 'http') ? $path : '/api/v1/doctor/shared-with-me'.$path, [], ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en']);
    }

    /** The live shares of a person, as "My shares" reads them. @return list<DoctorShare> */
    public static function live(Person $person): array
    {
        return app(DoctorShares::class)->live($person->id);
    }

    /** @return list<DoctorShare> */
    public static function ended(Person $person): array
    {
        return app(DoctorShares::class)->ended($person->id);
    }

    /** A paper with one stored picture. */
    public static function pictured(Person $person, User $uploader, string $title = 'Blood test report'): VaultItem
    {
        $file = app(FileStore::class)->storeGenerated(ObjectPath::vaultPage($person->id), 'the picture', 'image/jpeg', null, $person->id, $uploader->id);
        $item = VaultFixtures::item($person, ['title' => $title, 'uploaded_by' => $uploader->id, 'file_id' => $file->id]);
        VaultItemPage::factory()->create(['upload_session_id' => null, 'vault_item_id' => $item->id, 'page_no' => 1, 'file_id' => $file->id]);

        return $item;
    }

    /** Names a doctor of VaultFixtures::doctor(). @param array<string, mixed> $values */
    public static function named(string $doctorId, string $name, array $values = []): void
    {
        DB::table('doctors')->where('id', $doctorId)->update(['full_name' => $name] + $values);
    }

    /** Who got this notice, by login id, one entry a notice. @return list<string> */
    public static function noticed(string $key): array
    {
        return Notification::query()->where('template_key', $key)->orderBy('id')->pluck('user_id')->map(strval(...))->values()->all();
    }

    /** The login reset its PIN this long ago. */
    public static function pinReset(User $user, string $ago): void
    {
        $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->sub($ago)])->save();
    }
}
