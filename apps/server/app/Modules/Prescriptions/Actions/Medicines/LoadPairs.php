<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Prescriptions\Models\MedicineInteraction;
use App\Modules\Prescriptions\Support\ContentsByName;
use App\Modules\Prescriptions\Support\CsvFile;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/** Pairs of contents that do not go together, entered by one person and confirmed by another (plan-WP-17 decision 17). A changed pair is ended and written anew. */
final class LoadPairs
{
    public const array COLUMNS = ['content_a', 'content_b', 'severity', 'text_en'];

    private const array SEVERITIES = ['minor', 'moderate', 'major'];

    public function __construct(private readonly ContentsByName $contents, private readonly AuditLogger $audit) {}

    /**
     * @return array{new: int, changed: int, same: int, wrong: list<string>}
     *
     * @throws RxProblem second_person
     */
    public function handle(User $entered, User $confirmed, string $path): array
    {
        if ($entered->id === $confirmed->id || DB::scalar('SELECT users_same_person(?, ?)', [$entered->id, $confirmed->id]) === true) {
            throw new RxProblem('second_person', 403);
        }
        ['rows' => $rows, 'wrong' => $wrong] = CsvFile::read($path, self::COLUMNS, ['content_a', 'content_b', 'severity', 'text_en']);
        $names = [];
        foreach ($rows as $row) {
            array_push($names, AskAboutContent::plain($row['content_a']), AskAboutContent::plain($row['content_b']));
        }
        $known = $this->contents->of($names)['known'];
        $main = DB::table('ingredients')->whereIn('id', array_values($known))->pluck('name', 'id');
        $pairs = [];
        foreach ($rows as $line => $row) {
            $two = array_map(static fn (string $name): string => (string) ($main[$known[AskAboutContent::plain($name)] ?? ''] ?? ''), [$row['content_a'], $row['content_b']]);
            // In the order of the database, which has a CHECK on it.
            $two = array_map(strval(...), array_values((array) DB::selectOne('SELECT least(?::text, ?::text) AS a, greatest(?::text, ?::text) AS b', [...$two, ...$two])));
            $key = implode(' + ', $two);
            $why = match (true) {
                in_array('', $two, true) => 'names a content that is not on our list',
                $two[0] === $two[1] => 'names one content twice',
                ! in_array($row['severity'], self::SEVERITIES, true) => 'severity must be one of '.implode(', ', self::SEVERITIES),
                isset($pairs[$key]) => 'this pair stands twice',
                default => null,
            };
            if ($why !== null) {
                $wrong[] = "line {$line}: {$why}";

                continue;
            }
            $pairs[$key] = ['generic_a' => $two[0], 'generic_b' => $two[1], 'severity' => $row['severity'], 'text_en' => $row['text_en']];
        }
        if ($wrong !== []) {
            return ['new' => 0, 'changed' => 0, 'same' => 0, 'wrong' => $wrong];
        }

        return DB::transaction(function () use ($pairs, $entered, $confirmed): array {
            $count = ['new' => 0, 'changed' => 0, 'same' => 0, 'wrong' => []];
            ksort($pairs, SORT_STRING);
            foreach ($pairs as $pair) {
                $old = MedicineInteraction::query()->where('generic_a', $pair['generic_a'])->where('generic_b', $pair['generic_b'])->whereNull('ended_by')->first();
                if ($old !== null && ! $old->is_sample && $old->only(['severity', 'text_en']) === ['severity' => $pair['severity'], 'text_en' => $pair['text_en']]) {
                    $count['same']++;

                    continue;
                }
                $old?->update(['ended_by' => $entered->id, 'end_confirmed_by' => $confirmed->id]);
                $new = MedicineInteraction::query()->create([...$pair, 'is_sample' => false, 'entered_by' => $entered->id, 'confirmed_by' => $confirmed->id]);
                $this->audit->audit('pair.entered', $new, $old?->only(['severity', 'text_en']) ?? [], [...$pair, 'entered_by' => $entered->id, 'confirmed_by' => $confirmed->id]);
                $count[$old === null ? 'new' : 'changed']++;
            }

            return $count;
        }, 3);
    }
}
