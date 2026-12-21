<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ids\SystemActor;
use App\Core\Settings\Models\SettingChange;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\SaveBrand;
use Illuminate\Http\Request;

/**
 * The brand version history of AD-38 (plan-WP-09 decision 56): the `setting_changes` rows of the five brand keys,
 * newest first, page mode. Each row carries the brand_version it made: the number of brand `set` changes up to and
 * including it, in the order brandVersion() counts them (effective_from, then id). A logo value is also given as the
 * link of its picture (served while a brand save named it, decision 28).
 */
final class BrandHistory
{
    public function __construct(private readonly AuditActorLabels $actors) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>, links: array<string, ?string>} */
    public function page(Request $request): array
    {
        $query = SettingChange::query()
            ->select('setting_changes.*')
            ->selectRaw(<<<'SQL'
                CASE WHEN setting_changes.action = 'set' THEN (
                    SELECT count(*) FROM setting_changes b
                    WHERE b.key IN ('brand.name_en', 'brand.name_bn', 'brand.logo_file', 'brand.colour_tokens', 'brand.support_phone')
                      AND b.action = 'set'
                      AND (b.effective_from, b.id) <= (setting_changes.effective_from, setting_changes.id)
                ) END AS brand_version
                SQL)
            ->whereIn('key', array_keys(SaveBrand::FIELDS));

        $page = ListQuery::from($request)->sorts('changed_at')->defaultSort('-changed_at')->pages($query);
        /** @var list<SettingChange> $changes */
        $changes = $page->data;
        $people = $this->people(array_map(fn (SettingChange $change): string => (string) $change->changed_by, $changes));

        $rows = array_map(function (SettingChange $change) use ($people): array {
            $isLogo = $change->key === 'brand.logo_file';
            $version = $change->getAttribute('brand_version');

            return [
                'id' => (string) $change->id,
                'key' => (string) $change->key,
                'oldValue' => $change->old_value,
                'newValue' => $change->new_value,
                'oldLogoUrl' => $isLogo ? self::logoLink($change->old_value) : null,
                'newLogoUrl' => $isLogo ? self::logoLink($change->new_value) : null,
                'reason' => (string) $change->reason,
                'changedBy' => $people[strtolower((string) $change->changed_by)] ?? (string) $change->changed_by,
                'changedAt' => DhakaTime::toDhaka($change->changed_at)->toIso8601String(),
                'brandVersion' => $version === null ? null : (int) $version,
            ];
        }, $changes);

        return ['data' => $rows, 'meta' => $page->meta, 'links' => $page->links];
    }

    private static function logoLink(mixed $fileId): ?string
    {
        return is_string($fileId) ? PublicUrl::to('/brand/logo/'.strtolower($fileId)) : null;
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string> lower-case user id => display label
     */
    private function people(array $userIds): array
    {
        $people = [];
        $others = [];
        foreach (array_values(array_unique(array_map(strtolower(...), $userIds))) as $id) {
            if ($id === SystemActor::ID) {
                $people[$id] = Words::get('admin_settings.system_actor');
            } else {
                $others[] = $id;
            }
        }
        if ($others !== []) {
            $labels = $this->actors->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $others));
            foreach ($others as $i => $id) {
                $people[$id] = $labels[$i] ?? ShortAuditActorLabels::short($id);
            }
        }

        return $people;
    }
}
