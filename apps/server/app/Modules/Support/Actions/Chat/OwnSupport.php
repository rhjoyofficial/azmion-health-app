<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Support\Actions\EmergencyHelp;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OpenHours;

/** The support page of one login, patient or doctor (plan-WP-15 decisions 21 to 23). Only what this login wrote and what we answered. */
final class OwnSupport
{
    public function __construct(
        private readonly ThreadLines $lines,
        private readonly OpenHours $hours,
        private readonly EmergencyHelp $help,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> SupportPage without its addresses */
    public function handle(User $reader, ?string $before): array
    {
        $chat = $this->newest($reader, 'chat');
        $call = $this->newest($reader, 'call_back');

        return [
            'chat' => $chat === null ? null : ['isClosed' => $chat->status === 'closed', ...$this->lines->of($chat, $before)],
            // One that has ended is of no interest, except that nobody was reached: then the person may choose another time.
            'callBack' => $call === null || $call->preferred_call_at === null ? null : [
                'at' => $call->preferred_call_at->toIso8601ZuluString(), 'isOpen' => $call->status !== 'closed',
            ],
            'callTimes' => array_map(fn (array $free): array => ['from' => $free['from']->toIso8601ZuluString(), 'to' => $free['to']->toIso8601ZuluString()], $this->hours->callTimes()),
            ...$this->notAnEmergencyService(),
            // Shown as long as the conversation with the danger word is open. It never says that somebody was told.
            'isDanger' => array_any([$chat, $call], fn (?SupportThread $one): bool => $one !== null && $one->status !== 'closed' && $one->urgent_at !== null),
        ];
    }

    /** @return array{hours: array{from: string, to: string}, isOpen: bool, phone: string|null, help: array<string, mixed>} what stands above every field */
    public function notAnEmergencyService(): array
    {
        $help = $this->help->handle();

        return [
            'hours' => $this->hours->hours(), 'isOpen' => $this->hours->isOpen(), 'phone' => PhoneFormat::real((string) $this->settings->get('brand.support_phone')),
            'help' => ['number' => $help['number'], 'helplines' => $help['helplines']],
        ];
    }

    private function newest(User $reader, string $kind): ?SupportThread
    {
        return SupportThread::query()->where('user_id', $reader->id)->where('kind', $kind)->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
