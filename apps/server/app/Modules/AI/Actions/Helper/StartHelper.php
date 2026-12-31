<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\HelperTopic;
use App\Modules\AI\Support\Helper\DangerInTalk;
use App\Modules\AI\Support\Helper\PublishedTopics;
use App\Modules\AI\Support\Helper\ReportValues;
use App\Modules\AI\Support\Helper\Talks;

/** What stands on the page of the helper before anything is written (plan-WP-21, PA-75). Reading it begins no talk. */
final readonly class StartHelper
{
    public function __construct(private Talks $talks, private DangerInTalk $danger, private PublishedTopics $topics, private ShowMedicines $medicines, private ReportValues $values, private ShowTalk $show,
        private SettingsService $settings, private Clock $clock) {}

    /** @return array<string, mixed> */
    public function handle(User $user, string $personId): array
    {
        $this->talks->mayUse($user, $personId);
        $rule = $this->settings->json('ai.helper.rule_text');
        $talkId = AiChatSession::query()->where('user_id', $user->id)->where('person_id', strtolower($personId))->whereNull('closed_at')
            ->where('last_message_at', '>=', $this->clock->now()->subHours($this->settings->int('ai.helper.quiet_hours')))->value('id');

        return [
            'isOpen' => $this->danger->isReady(),
            'rule' => ['bn' => is_string($rule['bn'] ?? null) ? $rule['bn'] : '', 'en' => is_string($rule['en'] ?? null) ? $rule['en'] : ''],
            'topics' => $this->settings->bool('helper.general_info')
                ? array_values($this->topics->all()->map(static fn (HelperTopic $one): array => ['code' => $one->code, 'titleBn' => $one->title_bn, 'titleEn' => $one->title_en])->all()) : [],
            'medicines' => $this->medicines->handle($user, strtolower($personId)),
            'values' => $this->values->all($user, strtolower($personId)),
            'longest' => SendHelperMessage::LONGEST,
            'talk' => $talkId === null ? null : $this->show->handle($user, (string) $talkId),
        ];
    }
}
