<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

use Illuminate\Support\Facades\DB;

/**
 * Which logins used which device, by the mark an app sends (`device_sessions.device_fingerprint_hash`). The mark is a hint and no proof:
 * whoever installs the app again gets a new one. The website sends none, so a browser is not seen here (plan-WP-25, departure F1).
 */
final class MarkedDevices implements DeviceLogins
{
    /** Devices of staff, partners and health workers (their logins are staff) are left out: such a phone signs in a whole village. */
    private const string NO_WORKERS = "count(*) FILTER (WHERE u.account_kind IN ('staff','partner')) = 0";

    /** @return iterable<string, list<string>> hash in hex => the patient logins on it, for devices with more than so many */
    public function withMoreThan(int $logins): iterable
    {
        $rows = DB::cursor("SELECT encode(d.device_fingerprint_hash, 'hex') AS mark, json_agg(DISTINCT u.id) FILTER (WHERE ".self::PATIENT.') AS logins
              FROM device_sessions d JOIN users u ON u.id = d.user_id WHERE d.device_fingerprint_hash IS NOT NULL
             GROUP BY d.device_fingerprint_hash HAVING '.self::NO_WORKERS.' AND count(DISTINCT u.id) FILTER (WHERE '.self::PATIENT.') > ?', [$logins]);
        foreach ($rows as $row) {
            /** @var object{mark: string, logins: string} $row */
            /** @var list<string> $found */
            $found = json_decode($row->logins, true, flags: JSON_THROW_ON_ERROR);
            yield $row->mark => $found;
        }
    }

    private const string PATIENT = "u.account_kind = 'patient' AND u.status IN ('active','locked')";

    /** Every login that used this device, the newest first. */
    public function loginsOn(string $hash): array
    {
        return array_values(DB::table('device_sessions')->whereRaw("device_fingerprint_hash = decode(?, 'hex')", [bin2hex($hash)])
            ->groupBy('user_id')->orderByRaw('max(created_at) DESC, user_id')->pluck('user_id')->map(strval(...))->all());
    }

    /**
     * @param  list<string>  $marks  hashes in hex
     * @return list<string> those of $marks that no worker of ours signed in on
     */
    public function withoutWorkers(array $marks): array
    {
        $workers = $marks === [] ? [] : DB::table('device_sessions as d')->join('users as u', 'u.id', '=', 'd.user_id')->whereIn('u.account_kind', ['staff', 'partner'])
            ->whereRaw("d.device_fingerprint_hash IN (SELECT decode(value, 'hex') FROM json_array_elements_text(?::json))", [json_encode($marks, JSON_THROW_ON_ERROR)])
            ->selectRaw("DISTINCT encode(d.device_fingerprint_hash, 'hex') AS mark")->pluck('mark')->all();

        return array_values(array_diff($marks, $workers));
    }
}
