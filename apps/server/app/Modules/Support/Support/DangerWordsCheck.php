<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Health\HealthCheck;
use App\Modules\Support\Actions\Alarm\AlarmPhoneList;
use RuntimeException;

/**
 * Red when a danger word would wake nobody (plan-WP-15 decisions 22 and 34): no list of danger signs is published, so nothing is compared;
 * no phone is on the alarm list; or one belongs to a staff login that is closed. The page Alarm phones says which.
 */
final class DangerWordsCheck implements HealthCheck
{
    public function __construct(private readonly DangerWords $words, private readonly AlarmPhoneList $phones) {}

    public function name(): string
    {
        return 'danger_words';
    }

    public function run(): void
    {
        $phones = $this->phones->shown();
        $problem = match (true) {
            ! $this->words->isListed() => 'no list of danger signs is published: danger words are not looked for',
            $phones === [] => 'no phone is on the alarm list: nobody is woken',
            ! $this->phones->isWhole() => 'a phone of the alarm list has no number any more: nobody is woken by it',
            array_any($phones, fn (array $one): bool => $one['isLoginClosed']) => 'a phone of the alarm list belongs to a closed staff login',
            default => null,
        };
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
    }
}
