<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Site;

use App\Core\Settings\SettingsService;
use App\Modules\Prescriptions\Support\CheckedPaper;
use App\Modules\Prescriptions\Support\ComparedPaper;
use App\Modules\Prescriptions\Support\PaperState;
use App\Modules\Prescriptions\Support\RxText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/** The words of the page that checks a paper (plan-WP-17 decisions 32 to 35), as plain HTML for the oldest phone. */
final readonly class CheckPageView
{
    public function __construct(private SettingsService $settings) {}

    /** @param  'wrong_number'|'too_many_numbers'|null  $problem  with the six digits */
    public function paper(string $locale, string $base, string $path, CheckedPaper $paper, ?ComparedPaper $compared = null, ?string $problem = null): Response
    {
        $isThere = $paper->writtenOn !== '';

        return $this->page($locale, $paper->state->value, match ($paper->state) {
            PaperState::NotFound => 404,
            default => $problem === 'too_many_numbers' ? 429 : 200,
        }, [
            'base' => $base,
            'path' => $path,
            'endedOn' => $paper->endedOn === null ? null : self::date($paper->endedOn),
            'version' => $paper->version,
            'facts' => $isThere ? $this->facts($locale, $paper) : [],
            'hasForm' => $paper->state === PaperState::Genuine && $paper->hasNumber && $compared === null,
            'problem' => $problem,
            'compared' => $compared,
            'ageGroup' => $compared === null ? null : self::ageGroup($locale, $compared->ageFrom),
        ]);
    }

    public function tooMany(string $locale): Response
    {
        return $this->page($locale, 'too_many', 429, []);
    }

    /** @param  array<string, mixed>  $more */
    private function page(string $locale, string $state, int $status, array $more): Response
    {
        $phone = $this->settings->string('brand.support_phone');

        return response()->view('site.rx-check', [
            'locale' => $locale, 'state' => $state, 'other' => $locale === 'bn' ? 'en' : 'bn',
            'brand' => $this->settings->string($locale === 'bn' ? 'brand.name_bn' : 'brand.name_en') ?: $this->settings->string('brand.name_en'),
            'isSample' => $this->settings->get('system.sample_mode') === true,
            'phone' => $phone, 'dial' => preg_match('/^\+?[0-9][0-9 -]*$/', $phone) === 1 ? preg_replace('/[^0-9+]/', '', $phone) : null,
            'say' => static fn (string $key, array $values = []): string => RxText::in($locale, "rx_check_page.{$key}", $values),
            'base' => null, 'path' => null, 'endedOn' => null, 'version' => 0, 'facts' => [], 'hasForm' => false, 'problem' => null, 'compared' => null, 'ageGroup' => null,
            ...$more,
        ], $status);
    }

    /** @return array<string, string> */
    private function facts(string $locale, CheckedPaper $paper): array
    {
        $say = static fn (string $key, array $values = []): string => RxText::in($locale, "rx_check_page.{$key}", $values);
        $names = array_unique(array_filter($locale === 'bn' ? [$paper->doctorNameBn, $paper->doctorNameEn] : [$paper->doctorNameEn, $paper->doctorNameBn]));

        return array_filter([
            $say('doctor') => implode(', ', $names),
            $say('bmdc') => $paper->bmdcNumber,
            $say('written') => self::date($paper->writtenOn).' ('.self::ago($locale, $paper->writtenOn, $paper->today).')',
            $say('course') => match ($paper->isCourseOver) {
                true => $say('course_over'), false => $say('course_open'), null => ''
            },
            $say('version') => (string) $paper->version,
            $say('medicines') => (string) $paper->medicines,
        ], static fn (string $value): bool => $value !== '');
    }

    private static function ago(string $locale, string $day, string $today): string
    {
        $from = CarbonImmutable::parse($day, 'UTC');
        $to = CarbonImmutable::parse($today, 'UTC');
        $days = max(0, (int) $from->diffInDays($to));
        $months = (int) $from->diffInMonths($to);
        [$key, $n] = match (true) {
            $days === 0 => ['today', 0],
            $days === 1 => ['yesterday', 1],
            $months < 2 => ['days_ago', $days],
            $months < 24 => ['months_ago', $months],
            default => ['years_ago', intdiv($months, 12)],
        };

        return RxText::in($locale, "rx_check_page.{$key}", ['n' => (string) $n]);
    }

    private static function ageGroup(string $locale, ?int $from): string
    {
        return match ($from) {
            null => RxText::in($locale, 'rx_check_page.age_unknown'),
            0 => RxText::in($locale, 'rx_check_page.age_child'),
            default => RxText::in($locale, 'rx_check_page.age_group', ['from' => (string) $from, 'to' => (string) ($from + 9)]),
        };
    }

    private static function date(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->format('d/m/Y');
    }
}
