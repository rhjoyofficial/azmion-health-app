<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The registered data sections, erasure blockers and removal checks (plan-WP-08 decisions 31 and 33). Read from the
 * container's tags on every call, so nothing outlives a request and a test may tag a fake.
 */
final class PersonDataRegistry
{
    public const string SECTIONS = 'core.data_rights.sections';

    public const string USER_SECTIONS = 'core.data_rights.user_sections';

    public const string BLOCKERS = 'core.data_rights.blockers';

    public const string REMOVAL_CHECKS = 'core.data_rights.removal_checks';

    public const string WARNINGS = 'core.data_rights.warnings';

    public const string PAPERS = 'core.data_rights.papers';

    public function __construct(private readonly Container $app) {}

    /** @return list<PersonDataSection> in key order; two sections with one key are a bug */
    public function sections(): array
    {
        /** @var list<PersonDataSection> $sections */
        $sections = self::byKey(iterator_to_array($this->app->tagged(self::SECTIONS), false));

        return $sections;
    }

    /** @return list<UserDataSection> in key order */
    public function userSections(): array
    {
        /** @var list<UserDataSection> $sections */
        $sections = self::byKey(iterator_to_array($this->app->tagged(self::USER_SECTIONS), false));

        return $sections;
    }

    public function section(string $key): ?PersonDataSection
    {
        foreach ($this->sections() as $section) {
            if ($section->key() === $key) {
                return $section;
            }
        }

        return null;
    }

    /**
     * The words of the blockers that keep the person's data now. A word is stored on the request (`stopped_by`), so it is
     * one plain word; a blocker that answers anything else is a bug, and it stops the caller instead of being passed over.
     *
     * @return list<string>
     */
    public function blockersFor(string $personId): array
    {
        $words = [];
        foreach ($this->app->tagged(self::BLOCKERS) as $blocker) {
            /** @var ErasureBlocker $blocker */
            $word = $blocker->blocks($personId);
            if ($word !== null) {
                if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $word) !== 1) {
                    throw new LogicException('the blocker '.$blocker::class.' answers with something that is not one plain word');
                }
                $words[] = $word;
            }
        }

        return $words;
    }

    /** The day by which the office finds what the blocker with this word stops for; null when it has none, or stops no more. */
    public function dayOfBlocker(string $word, string $personId): ?CarbonImmutable
    {
        foreach ($this->app->tagged(self::BLOCKERS) as $blocker) {
            if ($blocker instanceof TellsItsDay && $blocker->blocks($personId) === $word) {
                return $blocker->day($personId);
            }
        }

        return null;
    }

    /** @return list<string> what this login should know before it asks for the deletion of the person; nothing of it stops one */
    public function warningsFor(string $personId, string $loginId): array
    {
        $words = [];
        foreach ($this->app->tagged(self::WARNINGS) as $warning) {
            /** @var ErasureWarning $warning */
            $words[] = $warning->warns($personId, $loginId);
        }

        return array_values(array_filter($words));
    }

    /** @return list<literal-string> conditions on a row of `files`, one for each kind of paper a module keeps outside the vault */
    public function papersOutsideVault(bool $onlyForTheCopy = false): array
    {
        $conditions = [];
        foreach ($this->app->tagged(self::PAPERS) as $papers) {
            /** @var PapersOutsideVault $papers */
            if (! $onlyForTheCopy || $papers->goIntoTheCopy()) {
                $conditions[] = $papers->condition();
            }
        }

        return $conditions;
    }

    /** @return list<string> the live items that stop removing the dependant now */
    public function liveItemsFor(string $personId): array
    {
        $items = [];
        foreach ($this->app->tagged(self::REMOVAL_CHECKS) as $check) {
            /** @var PersonRemovalCheck $check */
            array_push($items, ...$check->liveItems($personId));
        }

        return $items;
    }

    /**
     * @param  list<PersonDataSection|UserDataSection>  $sections
     * @return list<PersonDataSection|UserDataSection>
     */
    private static function byKey(array $sections): array
    {
        $keyed = [];
        foreach ($sections as $section) {
            if (array_key_exists($section->key(), $keyed)) {
                throw new LogicException("two data sections have the key {$section->key()}");
            }
            $keyed[$section->key()] = $section;
        }
        ksort($keyed);

        return array_values($keyed);
    }
}
