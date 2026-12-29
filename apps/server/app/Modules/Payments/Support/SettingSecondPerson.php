<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\Contracts\SecondPerson;
use App\Core\Settings\InvalidSettingValue;
use App\Models\User;
use Ramsey\Uuid\Uuid;

/** A change of a setting that waits for a second person, kept with all other requests about money (plan-WP-13 decision 47). */
final readonly class SettingSecondPerson implements SecondPerson
{
    public const string KIND = 'setting_value';

    /** `money_approvals_reason_check` */
    private const int REASON_MIN = 10;

    public function __construct(private TwoPeople $people) {}

    public function ask(string $key, mixed $value, string $askedBy, string $reason): bool
    {
        if (mb_strlen(trim($reason)) < self::REASON_MIN) {
            throw InvalidSettingValue::because($key, 'needs a reason of at least '.self::REASON_MIN.' letters');
        }
        try {
            $this->people->ask(self::KIND, self::subject($key), 0, User::query()->findOrFail($askedBy), trim($reason), payload: ['key' => $key, 'value' => $value]);
        } catch (PaymentProblem $e) {
            return $e->problem === 'waits_already' ? false : throw $e;
        }

        return true;
    }

    /** A setting has a word for a name, a request an id: always the same one for the same setting. */
    public static function subject(string $key): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_OID, 'setting:'.$key)->toString();
    }
}
