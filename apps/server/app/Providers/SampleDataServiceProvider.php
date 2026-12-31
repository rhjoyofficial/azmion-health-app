<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Sample\SampleMode;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the sample data parts (plan-WP-05 decisions 26 and 27, R16) on the SampleMode::DATA tag, in tag order.
 *
 * Production guard, layer (b) of four: the parts are registered only when APP_ENV is local or testing AND their
 * classes exist. They live in database/sample under Database\Sample, mapped in composer autoload-dev only, so a
 * production install (`composer install --no-dev`) does not hold them at all (layer a). SampleRunner refuses outside
 * local and testing or with sample mode off (layer c), and each part checks sample mode again in seed() (layer d).
 */
final class SampleDataServiceProvider extends ServiceProvider
{
    /**
     * Tag order (R16: the logins need the specialities, the sample lab and the fee rows; rule data needs the ADM; the
     * WP-09 admin part needs the staff and partner logins, plan-WP-09 decision 51; the website of WP-10 puts topics on
     * its posts, plan-WP-10 decision 25; the health videos need the topics of the catalogue, decision 24b; the bookings
     * need the people, the doctors and their times, and go before them at a reset, plan-WP-12; the money hangs on the
     * bookings, so it comes after them and goes before them, plan-WP-13; a complaint names a booking and a conversation names
     * a login, so support goes before both, plan-WP-15; the vault part comes after them: a
     * paper can name a consult (vault_items.consult_id, ON DELETE RESTRICT), so a reset empties the vaults before the
     * bookings go, plan-WP-18 decision 55; the calls are last: a line beside a call can name a file of the record, plan-WP-16).
     * An order at a partner names a basket and a paper of the vault names an order, so orders stand between the two, plan-WP-22.
     * The perks need two logins, and the baskets that used a code go before the code, plan-WP-14.
     */
    private const array PARTS = [
        'Database\Sample\CatalogueSample',
        'Database\Sample\PartnerSample',
        'Database\Sample\LoginsSample',
        'Database\Sample\PerksSample',
        'Database\Sample\PeopleSample',
        'Database\Sample\DoctorsSample',
        'Database\Sample\MedicineSample',
        'Database\Sample\RuleDataSample',
        'Database\Sample\AdminSample',
        'Database\Sample\WebsiteSample',
        'Database\Sample\VideoSample',
        'Database\Sample\BookingSample',
        'Database\Sample\MoneySample',
        'Database\Sample\ServiceSample',
        'Database\Sample\SupportSample',
        'Database\Sample\VaultSample',
        'Database\Sample\CallSample',
    ];

    private const array ENVIRONMENTS = ['local', 'testing'];

    public function register(): void
    {
        $parts = self::partsFor((string) $this->app->environment());
        if ($parts !== []) {
            $this->app->tag($parts, SampleMode::DATA);
        }
    }

    /** @return list<class-string> the parts registered in this environment, in tag order */
    public static function partsFor(string $environment): array
    {
        if (! in_array($environment, self::ENVIRONMENTS, true)) {
            return [];
        }

        $parts = [];
        foreach (self::PARTS as $class) {
            if (! class_exists($class)) {
                return [];
            }
            $parts[] = $class;
        }

        return $parts;
    }
}
