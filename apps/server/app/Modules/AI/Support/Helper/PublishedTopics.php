<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\AI\Models\HelperTopic;
use Illuminate\Database\Eloquent\Collection;

/** The approved topics that are published now (plan-WP-21 decisions 7 and 10), in their order. */
final class PublishedTopics
{
    /** @var array{version: string, topics: Collection<int, HelperTopic>}|null a published list never changes, so it is read once */
    private ?array $list = null;

    public function __construct(private readonly RuleSetService $rules) {}

    /** @return Collection<int, HelperTopic> */
    public function all(): Collection
    {
        try {
            $version = $this->rules->active(RuleSetKind::HelperTopics)->id;
        } catch (NoActiveRuleSet) {
            return new Collection;
        }
        if ($this->list === null || $this->list['version'] !== $version) {
            $this->list = ['version' => $version, 'topics' => HelperTopic::query()->where('rule_set_id', $version)->orderBy('sort')->orderBy('id')->get()];
        }

        return $this->list['topics'];
    }

    public function byCode(string $code): ?HelperTopic
    {
        return $this->all()->firstWhere('code', $code);
    }
}
