<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;

/**
 * A data-rights request as the patient website and the app show it (types/accounts-pages.d.ts DataRequestRow; spec/05
 * for the app). The asker's own words are never part of a row: they are read on the form that sent them and by
 * operations only. The outcome is what operations wrote to the one who asked, so only that login reads it: another
 * manager of the same dependant sees the type, the status and the dates. An accepted deletion (CR-28) has the last day to
 * come back, and for a dependant the way to keep the record; nothing about that person can be cancelled meanwhile.
 */
final class DataRequestRows
{
    public function __construct(private readonly ExportJobs $exports, private readonly SettingsService $settings, private readonly Clock $clock) {}

    /**
     * @param  list<DataRightsRequest>  $requests
     * @return list<array<string, mixed>> DataRequestRow, in the order given
     */
    public function forPage(array $requests, User $viewer): array
    {
        $people = Person::query()->whereIn('id', array_map(fn (DataRightsRequest $request): string => $request->person_id, $requests))->get(['id', 'user_id', 'display_name', 'deleted_at'])->keyBy('id');
        $off = SwitchedOff::requestsOf(array_values(array_unique(array_map(fn (DataRightsRequest $request): string => $request->person_id, $requests))));
        $jobs = $this->jobs($requests);
        $max = $this->maxDownloads();

        return array_map(function (DataRightsRequest $request) use ($people, $off, $jobs, $max, $viewer): array {
            $export = isset($jobs[$request->export_job_id]) ? $this->exports->view($jobs[$request->export_job_id], $max) : null;
            $person = $people->get($request->person_id);
            // What operations opened for a removed dependant is shown to the former family, not theirs to stop.
            $cancels = ! isset($off[$request->person_id]) && in_array($request->status, DataRequests::OPEN, true) && ($person?->deleted_at === null || $request->getAttribute('origin') !== 'operations');

            return [
                'requestId' => $request->id,
                'person' => ['personId' => $request->person_id, 'name' => (string) $person?->display_name],
                'type' => $request->type,
                'status' => $request->status,
                'origin' => (string) $request->getAttribute('origin'),
                'createdAt' => PeopleLists::iso($request->created_at),
                'dueAt' => PeopleLists::iso($request->due_at),
                'closedAt' => $request->closed_at === null ? null : PeopleLists::iso($request->closed_at),
                'outcome' => $request->requested_by === $viewer->id ? $request->outcome_enc : null,
                'export' => $export === null ? null : [
                    'status' => $export['status'],
                    'expiresAt' => $export['expiresAt'] === null ? null : PeopleLists::iso($export['expiresAt']),
                    'downloadsLeft' => $export['downloadsLeft'],
                ],
                'cancelUrl' => $cancels ? "/app/data-requests/{$request->id}/cancel" : null,
                'downloadUrl' => $export !== null && $export['status'] === 'ready' && $export['downloadsLeft'] > 0 ? "/app/data-requests/{$request->id}/download" : null,
                'switchedOff' => $this->switchedOff($request, $person),
            ];
        }, $requests);
    }

    /** @return array<string, mixed> one request for the app */
    public function forApi(DataRightsRequest $request, User $viewer): array
    {
        return $this->forApiList([$request], $viewer)[0];
    }

    /**
     * @param  list<DataRightsRequest>  $requests
     * @return list<array<string, mixed>> the requests for the app, in the order given
     */
    public function forApiList(array $requests, User $viewer): array
    {
        $jobs = $this->jobs($requests);
        $max = $this->maxDownloads();

        return array_map(function (DataRightsRequest $request) use ($jobs, $max, $viewer): array {
            $export = isset($jobs[$request->export_job_id]) ? $this->exports->view($jobs[$request->export_job_id], $max) : null;

            return [
                'id' => $request->id,
                'person_id' => $request->person_id,
                'type' => $request->type,
                'status' => $request->status,
                'origin' => (string) $request->getAttribute('origin'),
                'created_at' => PeopleLists::iso($request->created_at),
                'due_at' => PeopleLists::iso($request->due_at),
                'closed_at' => $request->closed_at === null ? null : PeopleLists::iso($request->closed_at),
                'outcome' => $request->requested_by === $viewer->id ? $request->outcome_enc : null,
                'export' => $export === null ? null : [
                    'status' => $export['status'],
                    'expires_at' => $export['expiresAt'] === null ? null : PeopleLists::iso($export['expiresAt']),
                    'downloads_left' => $export['downloadsLeft'],
                ],
                'erase_after' => $request->status === 'switched_off' && $request->erase_after !== null ? PeopleLists::iso($request->erase_after) : null,
            ];
        }, $requests);
    }

    /**
     * The last day to come back; that day still counts. The own account is kept at the sign-in gate, so only a dependant of
     * a live family has the address.
     *
     * @return array{eraseAfter: string, datePassed: bool, keepUrl: string|null}|null
     */
    private function switchedOff(DataRightsRequest $request, ?Person $person): ?array
    {
        if ($request->status !== 'switched_off' || $request->erase_after === null) {
            return null;
        }

        return [
            'eraseAfter' => PeopleLists::iso($request->erase_after),
            'datePassed' => $request->erase_after->lessThan($this->clock->now()),
            'keepUrl' => $request->getAttribute('origin') !== DataRequests::RESTORE && $person !== null && $person->user_id === null && $person->deleted_at === null ? "/app/data-requests/{$request->id}/keep" : null,
        ];
    }

    public function maxDownloads(): int
    {
        return $this->settings->int('data_rights.export_max_downloads');
    }

    /**
     * @param  list<DataRightsRequest>  $requests
     * @return array<string, object{id: string, status: string, person_id: string, requested_by: string, file_id: ?string, expires_at: ?string, download_count: int}>
     */
    private function jobs(array $requests): array
    {
        return $this->exports->many(array_values(array_filter(array_map(fn (DataRightsRequest $request): ?string => $request->export_job_id, $requests))));
    }
}
