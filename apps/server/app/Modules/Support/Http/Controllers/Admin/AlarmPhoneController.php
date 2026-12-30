<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Phone\BdPhone;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Alarm\AlarmPhoneList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Who is woken at night (plan-WP-15 decision 34): admins only, each change with a fresh second step. The name and the number that wait for
 * their code stay in the session of this admin, never in a hidden field: what is confirmed is what the code was sent to.
 */
final class AlarmPhoneController
{
    private const string WAITING = 'support.alarm_phone';

    public function index(Request $request, AlarmPhoneList $phones): Response
    {
        $waiting = $request->session()->get(self::WAITING);

        return AuthPages::render('admin/support/alarm-phones', [
            'phones' => $phones->shown(),
            'most' => AlarmPhones::MOST,
            'waiting' => is_array($waiting) ? ['name' => (string) $waiting['name'], 'phone' => BdPhone::mask((string) $waiting['phone'])] : null,
            'phonesUrl' => '/admin/support/alarm-phones',
        ]);
    }

    public function ask(Request $request, AlarmPhoneList $phones): RedirectResponse
    {
        /** @var array{name: string, phone: string} $given */
        $given = $request->validate(['name' => ['required', 'string', 'max:60'], 'phone' => ['required', 'string', 'max:20']]);
        $number = $phones->ask($given['phone'], UiPreferences::for($request)->locale());
        $request->session()->put(self::WAITING, ['name' => trim($given['name']), 'phone' => $number]);

        return self::back('phone_code_sent');
    }

    public function confirm(Request $request, AlarmPhoneList $phones): RedirectResponse
    {
        /** @var array{code: string} $given */
        $given = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $waiting = $request->session()->get(self::WAITING);
        if (! is_array($waiting)) {
            return self::back(null);
        }
        $phones->confirm((string) $waiting['name'], (string) $waiting['phone'], $given['code']);
        $request->session()->forget(self::WAITING);

        return self::back('phone_added');
    }

    public function remove(Request $request, int $place, AlarmPhoneList $phones): RedirectResponse
    {
        /** @var array{phone: string} $given */
        $given = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $phones->remove($place, $given['phone']);

        return self::back('phone_removed');
    }

    private static function back(?string $toast): RedirectResponse
    {
        if ($toast !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("support_office.toast.{$toast}")]);
        }

        return redirect()->back(303, [], PublicUrl::to('/admin/support/alarm-phones'));
    }
}
