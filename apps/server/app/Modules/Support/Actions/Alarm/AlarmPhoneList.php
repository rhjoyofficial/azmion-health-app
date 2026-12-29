<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Alarm;

use App\Core\Phone\BdPhone;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * The phones that are woken by a danger word (plan-WP-15 decision 34, `support.alarm_phones`): nobody to five, each only after a code that
 * was sent to it was typed here. Every change is a change of the setting, with its history and its line in the audit log; both hold
 * the mask alone, the whole number is with AlarmPhoneNumbers.
 */
final class AlarmPhoneList
{
    public function __construct(private readonly SettingsService $settings, private readonly RequestCode $codes, private readonly VerifyCode $check, private readonly AlarmPhoneNumbers $numbers) {}

    /** @return list<array{place: int, name: string, phone: string, isLoginClosed: bool}> the number masked; closed: a staff login that is no longer active */
    public function shown(): array
    {
        $phones = $this->stored();
        $closed = User::query()->where('account_kind', 'staff')->where('status', '<>', 'active')->get()
            ->map(fn (User $user): ?string => $user->phone_enc)->filter()->map(AlarmPhones::proofOf(...))->flip();

        return array_map(fn (int $place, array $one): array => [
            'place' => $place, 'name' => $one['name'], 'phone' => $one['phone'], 'isLoginClosed' => $closed->has($one['proof']),
        ], array_keys($phones), $phones);
    }

    /**
     * Sends the code to the phone that shall be added.
     *
     * @return string the number in its one spelling
     *
     * @throws SupportProblem
     */
    public function ask(string $phone, string $locale): string
    {
        $number = BdPhone::tryParse($phone) ?? throw new SupportProblem('phone_invalid', 422, 'phone');
        $this->mayAdd($number);
        try {
            $this->codes->handle($number, CodePurpose::AlarmPhone->value, Surface::Admin, $locale, serverPurpose: CodePurpose::AlarmPhone);
        } catch (CodeProblem) {
            throw new SupportProblem('code_not_sent', 422, 'phone');
        }

        return $number;
    }

    /** @throws SupportProblem 422 the code is wrong or its time is over */
    public function confirm(string $name, string $number, string $code): void
    {
        if (! $this->check->handle($number, CodePurpose::AlarmPhone->value, Surface::Admin, $code, CodePurpose::AlarmPhone)->passed) {
            throw new SupportProblem('code_wrong', 422, 'code');
        }
        $this->change(function (array $phones) use ($name, $number): array {
            $this->mayAdd($number);
            $this->numbers->keep($number);

            return [...$phones, ['name' => $name, 'phone' => BdPhone::mask($number), 'proof' => AlarmPhones::proofOf($number)]];
        }, 'support_office.phones.added');
    }

    /** @param  string  $masked  as the page showed it: whoever pressed on an old page takes nobody else off */
    public function remove(int $place, string $masked): void
    {
        $this->change(function (array $phones) use ($place, $masked): array {
            if (! isset($phones[$place]) || $phones[$place]['phone'] !== $masked) {
                throw new SupportProblem('phones_changed', 409);
            }
            unset($phones[$place]);

            return array_values($phones);
        }, 'support_office.phones.removed');
    }

    /** Does every phone of the list have its number? Without it nobody is woken by that one. */
    public function isWhole(): bool
    {
        $phones = $this->stored();

        return count(AlarmPhoneNumbers::of(array_column($phones, 'proof'))) === count($phones);
    }

    /** @param  callable(list<array{name: string, phone: string, proof: string}>): list<array{name: string, phone: string, proof: string}>  $work */
    private function change(callable $work, string $reason): void
    {
        DB::transaction(function () use ($work, $reason): void {
            // The lock of every settings write: two admins at once lose nobody.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [SettingsService::WRITE_LOCK]);
            $this->settings->set(AlarmPhones::KEY, $work($this->stored()), SettingScope::global(), Words::get($reason));
        }, 2);
    }

    private function mayAdd(string $number): void
    {
        $phones = $this->stored();
        if (in_array(AlarmPhones::proofOf($number), array_column($phones, 'proof'), true)) {
            throw new SupportProblem('phone_there', 422, 'phone');
        }
        if (count($phones) >= AlarmPhones::MOST) {
            throw new SupportProblem('phones_full', 422, 'phone', ['n' => AlarmPhones::MOST]);
        }
    }

    /** @return list<array{name: string, phone: string, proof: string}> */
    private function stored(): array
    {
        /** @var list<array{name: string, phone: string, proof: string}> */
        return (array) $this->settings->fresh(AlarmPhones::KEY);
    }
}
