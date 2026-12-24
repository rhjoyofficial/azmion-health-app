<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Http\Requests\Schedule\AddExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\RemoveExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\WeeklyPlanRequest;
use App\Modules\Doctors\Http\Support\WeeklyPlanProps;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Policies\SchedulePolicy;
use App\Modules\Doctors\Support\DoctorRows;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The doctor app's twin of DC-17 (spec/05 `/doctor/me/schedule` and `/doctor/me/leaves`): the same requests and Actions as
 * the console, for the doctor of the token. The version of the plan is the ETag; a stale `If-Match` answers 412.
 */
final class OwnScheduleController
{
    public function show(Request $request, WeeklyPlanProps $props): JsonResponse
    {
        $plan = $props->plan(self::ownDoctor($request), self::user($request), '');

        return self::answer($plan['version'], [
            'version' => $plan['version'],
            'blocks' => array_map(fn (array $block): array => [
                'weekday' => $block['weekday'], 'start' => $block['start'], 'end' => $block['end'], 'slot_minutes' => $block['slotMinutes'],
                'modes' => $block['modes'], 'speciality_id' => $block['specialityId'], 'valid_from' => $block['validFrom'], 'valid_to' => $block['validTo'],
            ], $plan['blocks']),
            'kept_consults' => self::keptProps($plan['keptConsults']),
            'specialities' => array_map(fn (array $row): array => ['id' => $row['id'], 'name_bn' => $row['name']['bn'], 'name_en' => $row['name']['en']], $plan['specialities']),
            'default_slot_minutes' => $plan['defaultSlotMinutes'],
            'effective_from' => $plan['effectiveFrom'],
            'max_blocks' => $plan['maxBlocks'],
        ]);
    }

    public function update(WeeklyPlanRequest $request, SaveWeeklyPlan $save): JsonResponse
    {
        $answer = $save->handle(self::ownDoctor($request)->id, $request->effectiveFrom(), $request->blocks(), $request->sentVersion(), self::user($request));

        return self::answer($answer['version'], [
            'version' => $answer['version'], 'times_added' => $answer['made'], 'times_removed' => $answer['withdrawn'], 'kept_consults' => self::kept($answer['kept']),
        ]);
    }

    /** Every exception that is not over, soonest first; the doctor reads own notes only (R9, M2). */
    public function leaves(Request $request, Clock $clock): JsonResponse
    {
        [$user, $now] = [self::user($request), $clock->now()];
        $query = self::ownDoctor($request)->scheduleExceptions()->getQuery()->with('creator:id,account_kind')->where('ends_at', '>', $now);
        /** @var Paginated<ScheduleException> $page */
        $page = ListQuery::from($request)->sorts('starts_at')->defaultSort('starts_at')->cursor($query);

        return $page->through(fn (ScheduleException $row): array => self::leave($row, $user, $now))->toResponse($request)
            ->header('Cache-Control', 'no-store');
    }

    /** 201 with the leave and the consults that stand inside it: the doctor deals with them (FR-DPT-09). */
    public function addLeave(AddExceptionRequest $request, AddScheduleException $add, Clock $clock): JsonResponse
    {
        $user = self::user($request);
        $answer = $add->handle(self::ownDoctor($request)->id, $request->values(), $user);

        return self::answer($answer['version'], [
            'leave' => self::leave($answer['exception'], $user, $clock->now()), 'version' => $answer['version'], 'kept_consults' => self::kept($answer['kept']),
        ], 201);
    }

    public function removeLeave(RemoveExceptionRequest $request, ScheduleException $exception, RemoveScheduleException $remove): JsonResponse
    {
        $answer = $remove->handle(self::ownDoctor($request)->id, $exception->id, self::user($request));

        return self::answer($answer['version'], ['version' => $answer['version'], 'kept_consults' => self::kept($answer['kept'])]);
    }

    /** @return array<string, mixed> */
    private static function leave(ScheduleException $row, User $reader, CarbonInterface $now): array
    {
        return [
            'id' => $row->id, 'kind' => $row->kind,
            'starts_at' => WeeklyPlanProps::iso($row->starts_at), 'ends_at' => WeeklyPlanProps::iso($row->ends_at),
            'note' => WeeklyPlanProps::noteFor($row, $reader, $row->creator?->account_kind === 'staff'),
            'slot_minutes' => $row->slot_minutes, 'modes' => $row->modes, 'speciality_id' => $row->speciality_id,
            'can_remove' => SchedulePolicy::mayRemove(false, $row->kind, $row->ends_at, $now),
        ];
    }

    /**
     * @param  list<array{starts_at: CarbonInterface, ends_at: CarbonInterface, status: string, ...}>  $times
     * @return list<array{starts_at: string, ends_at: string, status: string}>
     */
    private static function kept(array $times): array
    {
        return self::keptProps(WeeklyPlanProps::kept($times));
    }

    /**
     * @param  list<array{startsAt: string, endsAt: string, status: string}>  $times
     * @return list<array{starts_at: string, ends_at: string, status: string}>
     */
    private static function keptProps(array $times): array
    {
        return array_map(fn (array $time): array => ['starts_at' => $time['startsAt'], 'ends_at' => $time['endsAt'], 'status' => $time['status']], $times);
    }

    /** @param  array<string, mixed>  $body */
    private static function answer(int $version, array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['ETag' => "W/\"{$version}\"", 'Cache-Control' => 'no-store']);
    }

    private static function ownDoctor(Request $request): Doctor
    {
        return Doctor::query()->whereIn('id', DoctorRows::ownIds(self::user($request)))->firstOrFail();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
