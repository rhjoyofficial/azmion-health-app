<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Time\DigitStyle;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * What the two commands that go around the rule of two people share: a reason, a first look that changes nothing, and the change only
 * with --do. Whoever can run them stands on the server as root: no page and no schedule leads here.
 */
trait ByHand
{
    /** How long the person has to sign in and set a PIN. */
    private const int HOURS = 1;

    public function handle(): int
    {
        try {
            $reason = $this->reason();
            $this->line($this->look());
            if (! (bool) $this->option('do')) {
                $this->line('Nothing was changed. Is this number in their hand now? Then again with --do.');

                return self::SUCCESS;
            }
            $this->line($this->change("By hand on the server: {$reason}"));

            return self::SUCCESS;
        } catch (NotDone $no) {
            $words = $no->getMessage();
        } catch (ValidationException $no) {
            $words = $no->getMessage();
        } catch (AccessProblem $no) {
            $words = match ($no->problem) {
                'phone_invalid' => 'this is no mobile number of Bangladesh.',
                'phone_in_use' => 'a staff account has this number already.',
                default => $no->problem,
            };
        } catch (QueryException $no) {
            // Its own message holds the values of the query.
            $words = "the database said no ({$no->getCode()}). Look again without --do.";
        }
        $this->error("NOT DONE: {$words}");

        return self::FAILURE;
    }

    /** What the change is about, in words. @throws NotDone */
    abstract private function look(): string;

    /** Makes the change and says how it goes on. @throws NotDone */
    abstract private function change(string $reason): string;

    /** It stays in the audit trail for ever, so it holds no number of a person. */
    private function reason(): string
    {
        $reason = trim((string) $this->option('reason'));
        $length = mb_strlen($reason);
        if ($length < 10 || $length > AccessGuard::REASON_MAX) {
            throw new NotDone('say a --reason of ten letters or more, and not above '.AccessGuard::REASON_MAX.'.');
        }
        if (preg_match('/1[3-9]\d{8}/', (string) preg_replace('/[\s\x{00A0}\-]+/u', '', DigitStyle::Latin->apply($reason))) === 1) {
            throw new NotDone('leave the phone number out of the reason, it stays there for ever.');
        }

        return $reason;
    }

    private static function lastThree(?string $phone): string
    {
        return substr((string) $phone, -3);
    }
}
