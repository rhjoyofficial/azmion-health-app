<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Templates;

use App\Models\User;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\DoctorPortal\Support\OwnShelf;
use App\Modules\Prescriptions\Reads\MedicinesNow;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives the page what stands in a template, with the names and contents of today (plan-WP-19 decision 10). It writes into no prescription:
 * the page puts the lines into its draft, and SaveDraft checks each as if it was typed. A medicine that is no longer there is told by
 * its name and comes without a line.
 */
final readonly class TakeTemplate
{
    public function __construct(private MedicinesNow $medicines) {}

    /** @return array<string, mixed> WorkTakenTemplate */
    public function handle(User $user, string $templateId): array
    {
        $template = DoctorTemplate::query()->where('doctor_id', OwnShelf::doctor($user))->whereKey($templateId)->first() ?? throw new NotFoundHttpException;
        // Two windows at once: both are counted.
        $template->increment('use_count');
        /** @var array<string, mixed> $body */
        $body = $template->body;
        [$lines, $gone] = $this->lines((array) ($body['lines'] ?? []));

        return [
            'kind' => $template->kind,
            'lines' => $lines,
            'gone' => $gone,
            'adviceBn' => $body['adviceBn'] ?? null,
            'adviceEn' => $body['adviceEn'] ?? null,
            'followUpAfterDays' => $body['followUpAfterDays'] ?? null,
            'tests' => array_values((array) ($body['tests'] ?? [])),
            'note' => $template->kind === 'note' ? $body['note'] : null,
        ];
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $kept
     * @return array{0: list<array<string, mixed>>, 1: list<string>} RxLine[], and the names of what is gone
     */
    private function lines(array $kept): array
    {
        $medicines = $this->medicines->of(array_values(array_filter(array_column($kept, 'medicineId'))));
        $contents = $this->medicines->contents(array_values(array_unique(array_merge([], ...array_map(static fn (array $line): array => (array) ($line['contentIds'] ?? []), $kept)))));
        $lines = $gone = $keys = [];
        foreach ($kept as $line) {
            $ids = (array) ($line['contentIds'] ?? []);
            $now = $line['medicineId'] !== null ? ($medicines[$line['medicineId']] ?? null)
                : ($ids === [] || array_diff($ids, array_keys($contents)) !== [] ? null : [
                    'name' => $line['name'] ?? '', 'strength' => $line['strength'] ?? null,
                    'contents' => array_map(static fn (string $id): array => ['id' => $id, 'name' => $contents[$id]], array_values($ids)),
                ]);
            if ($now === null) {
                $gone[] = (string) ($line['name'] ?? '');

                continue;
            }
            $keys[$line['key']] = true;
            unset($line['contentIds']);
            $lines[] = [
                ...$line, 'name' => $now['name'], 'strength' => $now['strength'], 'contents' => $now['contents'],
                // A course that goes on from one that is gone is a course of its own.
                'continuesKey' => isset($keys[$line['continuesKey'] ?? '']) ? $line['continuesKey'] : null,
                'priorPaperId' => null, 'priorPaperSeen' => false, 'sentence' => null,
            ];
        }

        return [$lines, $gone];
    }
}
