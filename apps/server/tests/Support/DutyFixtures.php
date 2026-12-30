<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** The duty desk for tests (WP-12b group G): the supervisor of a shift, a page of the console, a call of the doctor app. */
final class DutyFixtures
{
    public const string DESK = '/console/duty';

    public const string LINE = '/console/duty/queue';

    public const string REASON = 'The doctor lost the line';

    /** The login of the supervisor whom QueueFixtures::shift() put on this shift. */
    public static function leader(DutyShift $shift): User
    {
        $doctorId = DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->where('role', 'supervisor')->value('doctor_id');

        return RosterFixtures::login(Doctor::query()->findOrFail($doctorId));
    }

    /** The own props of a page of the console, as the browser gets them. @return array<string, mixed> */
    public static function page(User $user, string $url, string $type): array
    {
        OfficeFixtures::signIn($user, Surface::Console);
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);

        return DutyPagesContract::own($type, $page['props']);
    }

    /** @param  array<string, mixed>  $data */
    public static function press(User $user, string $url, array $data = [], string $from = self::DESK): TestResponse
    {
        OfficeFixtures::signIn($user, Surface::Console);

        return OfficeFixtures::post($url, $data, $from);
    }

    /** @return array<string, string> the headers of the doctor app of this login */
    public static function app(User $user): array
    {
        return ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($user, ['app:doctor']), 'Accept-Language' => 'en'];
    }
}
