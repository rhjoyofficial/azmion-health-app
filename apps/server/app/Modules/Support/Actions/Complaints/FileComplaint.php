<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Support\VisitsToName;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\CaseNumber;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\Urgent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A complaint (plan-WP-15 decision 26). Everybody may file who may use the app, also a doctor and whoever is a party. The doctor of the
 * visit is written into "about whom" by the database in the same step. The date by which we answer stands on the complaint from now on.
 */
final class FileComplaint
{
    private const int MOST_A_DAY = 5;

    public function __construct(
        private readonly VisitsToName $visits,
        private readonly CaseNumber $numbers,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Urgent $urgent,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @throws SupportProblem */
    public function handle(User $filer, string $topic, string $words, bool $isClinical, ?string $bookingId): Complaint
    {
        $visit = $bookingId === null ? null : ($this->visits->ofFiler($filer, $bookingId) ?? throw new SupportProblem('visit_unknown', 422, 'visit'));
        // A doctor files for themself: the patient of the visit must not find a complaint in their own list.
        $personId = $filer->account_kind === 'doctor' ? null : ($visit->person_id ?? DB::table('persons')->where('user_id', $filer->id)->value('id'));

        return DB::transaction(function () use ($filer, $topic, $words, $isClinical, $visit, $personId): Complaint {
            User::query()->whereKey($filer->id)->lockForUpdate()->first(['id']);
            $now = $this->clock->now();
            $today = Complaint::query()->where('raised_by', $filer->id)->whereNull('contact_message_id')->where('created_at', '>=', DhakaTime::dayStart($now))->count();
            if ($today >= self::MOST_A_DAY) {
                throw new SupportProblem('complaints_enough', 429, values: ['n' => self::MOST_A_DAY]);
            }
            $alarm = $this->urgent->columns($words, $now);
            $complaint = Complaint::query()->create([
                'number' => $this->numbers->forComplaint(), 'person_id' => $personId, 'raised_by' => $filer->id, 'category' => $topic, 'clinical' => $isClinical,
                'booking_id' => $visit?->id, 'consult_id' => $visit === null ? null : $this->visits->consultOf($visit->id),
                'description_enc' => $words, 'status' => 'open', 'due_at' => $this->dueFrom($now), 'created_at' => $now, 'updated_at' => $now, ...$alarm,
            ])->refresh();
            $this->history->begin($complaint, $filer);
            $this->news->waits($complaint);
            if ($alarm !== []) {
                $this->news->danger($complaint);
                Urgent::ring();
            }

            return $complaint;
        }, 3);
    }

    /** The end of the last day, in Dhaka. */
    public function dueFrom(CarbonImmutable $from): CarbonImmutable
    {
        return DhakaTime::dayEnd($from->addDays($this->settings->int('complaints.resolve_days')))->subSecond();
    }
}
