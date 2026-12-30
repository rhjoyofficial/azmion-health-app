<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Quality;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\Doctors\Support\NotSelfRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Draws the consults of one day that a medical lead judges (FR-ADM-06, plan-WP-16 decision 38): a share of those that ended with a
 * recording, at least one when there was any, by the server's own random numbers, and evenly over the doctors: nobody comes twice before
 * everybody came once. Handed out in turn, first to whoever has the fewest open. Without a medical lead nothing is drawn and the day waits.
 */
final class DrawSample
{
    /** A day that waits is drawn for so long. */
    public const int DAYS_BACK = 7;

    private const int WHOLE = 10_000;

    public function __construct(private readonly NotSelfRule $notSelf, private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** @return int how many reviews were handed out for this day of Dhaka */
    public function handle(CarbonImmutable $day): int
    {
        $batch = $day->setTimezone('Asia/Dhaka')->format('Y-m-d');
        $share = $this->settings->int('quality.sample_bp');
        $leads = self::leads();
        if ($share === 0 || $leads === []) {
            return 0;
        }

        return DB::transaction(function () use ($day, $batch, $share, $leads): int {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["quality_sample:{$batch}"]);
            if (QualityReview::query()->where('sample_batch', $batch)->exists()) {
                return 0;
            }
            $byDoctor = $this->consultsOf($day);
            $wanted = intdiv(array_sum(array_map(count(...), $byDoctor)) * $share + self::WHOLE - 1, self::WHOLE);
            $open = QualityReview::query()->where('status', 'assigned')->selectRaw('reviewer_id, count(*) AS open')->groupBy('reviewer_id')->pluck('open', 'reviewer_id')->all();
            $drawn = 0;
            foreach (self::inTurn($byDoctor) as [$consultId, $doctorId]) {
                if ($drawn === $wanted) {
                    break;
                }
                $lead = $this->nextLead($leads, $open, $doctorId);
                if ($lead === null) {
                    continue;
                }
                QualityReview::query()->create([
                    'consult_id' => $consultId, 'sample_batch' => $batch, 'reviewer_id' => $lead, 'criteria' => $this->settings->get('quality.review_criteria'), 'assigned_at' => $this->clock->now(), 'status' => 'assigned',
                ]);
                $open[$lead] = (int) ($open[$lead] ?? 0) + 1;
                $drawn++;
            }

            return $drawn;
        }, 3);
    }

    /** @return array<string, User> */
    public static function leads(): array
    {
        return User::query()->where('status', 'active')->whereIn('id', DB::table('user_roles as h')->join('roles as r', 'r.id', '=', 'h.role_id')->where('r.code', 'ML')->whereNull('h.revoked_at')->select('h.user_id'))
            ->orderBy('id')->get()->keyBy('id')->all();
    }

    /** @return array<string, list<string>> consults by doctor, both in random order */
    private function consultsOf(CarbonImmutable $day): array
    {
        $start = $day->setTimezone('Asia/Dhaka')->startOfDay()->utc();
        $byDoctor = [];
        $rows = DB::table('consults as c')->join('recordings as r', 'r.consult_id', '=', 'c.id')
            ->where('c.ended_at', '>=', $start)->where('c.ended_at', '<', $start->addDay())->whereNotNull('c.doctor_id')->whereIn('r.status', ['ready', 'partial'])
            ->orderBy('c.id')->get(['c.id', 'c.doctor_id']);
        foreach ($rows as $row) {
            if (! OpenPiece::isShutByPatient((string) $row->id)) {
                $byDoctor[(string) $row->doctor_id][] = (string) $row->id;
            }
        }
        $doctors = array_keys($byDoctor);
        shuffle($doctors);
        $mixed = [];
        foreach ($doctors as $doctor) {
            $consults = $byDoctor[$doctor];
            shuffle($consults);
            $mixed[$doctor] = $consults;
        }

        return $mixed;
    }

    /**
     * @param  array<string, list<string>>  $byDoctor
     * @return iterable<array{string, string}> one of each doctor, then the second of each
     */
    private static function inTurn(array $byDoctor): iterable
    {
        for ($round = 0; $byDoctor !== []; $round++) {
            foreach ($byDoctor as $doctor => $consults) {
                if (! isset($consults[$round])) {
                    unset($byDoctor[$doctor]);

                    continue;
                }
                yield [$consults[$round], (string) $doctor];
            }
        }
    }

    /**
     * @param  array<string, User>  $leads
     * @param  array<string, int|string>  $open
     */
    private function nextLead(array $leads, array $open, string $doctorId): ?string
    {
        $ids = array_keys($leads);
        usort($ids, static fn (string $a, string $b): int => [(int) ($open[$a] ?? 0), $a] <=> [(int) ($open[$b] ?? 0), $b]);

        return array_find($ids, fn (string $id): bool => ! $this->notSelf->isSelf($leads[$id], $doctorId));
    }
}
