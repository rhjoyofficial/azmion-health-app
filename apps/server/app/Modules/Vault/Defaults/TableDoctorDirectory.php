<?php

declare(strict_types=1);

namespace App\Modules\Vault\Defaults;

use App\Core\Settings\SettingsService;
use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Contracts\ShareableDoctors;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Normalizer;

/**
 * The default answer of ShareableDoctors, from the table `doctors` (plan-WP-18 decision 40): approved, with a login that is active
 * (a doctor who cannot sign in cannot read the paper), and sample doctors in sample mode only, real ones outside it only.
 */
final class TableDoctorDirectory implements ShareableDoctors
{
    /** Letters Unicode writes in two ways, one sign or two; NFC always gives the two. A name may be stored either way. */
    private const array ONE_SIGN = ["\u{09A1}\u{09BC}" => "\u{09DC}", "\u{09A2}\u{09BC}" => "\u{09DD}", "\u{09AF}\u{09BC}" => "\u{09DF}"];

    public function __construct(private readonly SettingsService $settings) {}

    public function search(string $q, int $limit): array
    {
        $word = Normalizer::normalize($q, Normalizer::FORM_C) ?: $q;
        // % and _ are letters here, not a pattern.
        $patterns = array_map(fn (string $text): string => '%'.addcslashes($text, '%_\\').'%', array_unique([$word, strtr($word, self::ONE_SIGN)]));

        return array_values($this->doctors()
            ->where(function (Builder $names) use ($patterns): void {
                foreach ($patterns as $pattern) {
                    $names->orWhere('d.full_name', 'ilike', $pattern);
                }
            })
            ->orderBy('d.full_name')->orderBy('d.id')->limit($limit)->get()->map(self::doctor(...))->all());
    }

    public function find(string $doctorId): ?ShareableDoctor
    {
        $row = Str::isUuid($doctorId) ? $this->doctors()->where('d.id', $doctorId)->first() : null;

        return $row === null ? null : self::doctor($row);
    }

    private function doctors(): Builder
    {
        return DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.status', 'approved')->where('u.status', 'active')
            ->where('d.is_sample', $this->settings->bool('system.sample_mode'))
            ->select(['d.id', 'd.full_name', 'd.title', 'd.bmdc_number']);
    }

    private static function doctor(object $row): ShareableDoctor
    {
        $values = (array) $row;

        return new ShareableDoctor((string) $values['id'], (string) $values['full_name'], $values['title'] === null ? null : (string) $values['title'], (string) $values['bmdc_number']);
    }
}
