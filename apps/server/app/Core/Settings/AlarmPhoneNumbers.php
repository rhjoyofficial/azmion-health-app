<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The whole numbers of `support.alarm_phones`, sealed, in a table of their own (plan-WP-15 decision 41). The history of the settings and the
 * audit log are never changed and never deleted, so the setting itself holds only a mask and the proof that leads here. A number is here
 * for as long as the setting, or a change that is still to come, names it.
 */
final class AlarmPhoneNumbers
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** Before the setting names it, in the transaction that writes both. */
    public function keep(string $phone): void
    {
        DB::insert("INSERT INTO alarm_phones (phone_hash, phone_enc, created_at) VALUES (decode(?, 'hex'), ?, ?) ON CONFLICT DO NOTHING",
            [AlarmPhones::proofOf($phone), Crypt::encryptString($phone), $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }

    /**
     * @param  list<string>  $proofs
     * @return array<string, string> the whole numbers by their proof, in the order of the list; one that is not kept is left out
     */
    public static function of(array $proofs): array
    {
        $kept = $proofs === [] ? [] : DB::table('alarm_phones')->whereIn(DB::raw("encode(phone_hash, 'hex')"), $proofs)
            ->selectRaw("encode(phone_hash, 'hex') AS proof, phone_enc")->pluck('phone_enc', 'proof')->all();

        $numbers = [];
        foreach ($proofs as $proof) {
            if (isset($kept[$proof])) {
                $numbers[$proof] = Crypt::decryptString($kept[$proof]);
            }
        }

        return $numbers;
    }

    /** Takes away what no value of the setting names any more. */
    public function forgetOthers(): void
    {
        DB::transaction(function (): void {
            // Beside the lock of every settings write, or a phone that is being added now would go.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [SettingsService::WRITE_LOCK]);
            $named = [];
            foreach ($this->settings->valuesFrom(AlarmPhones::KEY, $this->clock->now()) as $value) {
                array_push($named, ...array_column((array) $value['value'], 'proof'));
            }
            DB::table('alarm_phones')->whereNotIn(DB::raw("encode(phone_hash, 'hex')"), $named)->delete();
        }, 3);
    }
}
