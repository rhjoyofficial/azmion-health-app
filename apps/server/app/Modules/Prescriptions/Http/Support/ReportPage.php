<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Support;

use App\Modules\DoctorPortal\Support\ReportChat;
use App\Modules\DoctorPortal\Support\ReportChats;
use App\Modules\DoctorPortal\Support\ReportLine;

/** A report and its answer as the two pages show it (RxReport in types/prescriptions-report.d.ts). */
final readonly class ReportPage
{
    public function __construct(private ReportChats $chats) {}

    /**
     * @param  callable(list<string>): array<string, array{title: string, url: string}>  $papers  the papers this reader may open, by file
     * @return array<string, mixed>
     */
    public function of(ReportChat $chat, callable $papers): array
    {
        $lines = $this->chats->lines($chat->id);
        $open = $papers(array_values(array_filter(array_map(static fn (ReportLine $one): ?string => $one->fileId, $lines))));

        return [
            'sentAt' => $chat->sentAt->toIso8601ZuluString(),
            'dueAt' => $chat->dueAt->toIso8601ZuluString(),
            'answeredAt' => $chat->answeredAt?->toIso8601ZuluString(),
            'notes' => array_values(array_map(static fn (ReportLine $one): array => ['text' => (string) $one->text, 'at' => $one->sentAt->toIso8601ZuluString()],
                array_filter($lines, static fn (ReportLine $one): bool => $one->side === 'patient' && $one->text !== null))),
            'papers' => array_values(array_filter(array_map(static fn (ReportLine $one): ?array => $one->fileId === null ? null : $open[$one->fileId] ?? null, $lines))),
            'answer' => self::answer($lines),
            'offersVisit' => array_any($lines, static fn (ReportLine $one): bool => $one->side === 'system' && $one->text === ReportChats::VISIT_OFFERED),
        ];
    }

    /**
     * @param  list<ReportLine>  $lines
     * @return array{text: string, doctor: string, number: string}|null
     */
    private static function answer(array $lines): ?array
    {
        $line = array_find($lines, static fn (ReportLine $one): bool => $one->side === 'doctor');

        return $line === null ? null : ['text' => (string) $line->text, 'doctor' => (string) $line->doctorName, 'number' => (string) $line->doctorNumber];
    }
}
