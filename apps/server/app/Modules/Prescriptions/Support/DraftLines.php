<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\MedicineRule;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The lines of a draft, written anew at every save (plan-WP-17 decisions 4 to 6). A line that was there keeps its id, because the doctor's
 * answers hang on it. A medicine of the list brings its own name and contents; the page cannot say what is in it.
 */
final class DraftLines
{
    public function __construct(private readonly VaultItemPolicy $papers, private readonly DosePlan $plan) {}

    /**
     * @param  list<array<string, mixed>>  $lines  checked by SaveDraftRequest
     *
     * @throws ValidationException
     */
    public function write(User $doctor, Prescription $prescription, PrescriptionVersion $version, array $lines): void
    {
        $before = PrescriptionItem::query()->where('version_id', $version->id)->get()->keyBy('id');
        $medicines = Medicine::query()->with('ingredients')->whereKey(array_filter(array_column($lines, 'medicineId')))->get()->keyBy('id');
        $ids = [];
        $rows = [];
        foreach ($lines as $i => $line) {
            $key = (string) $line['key'];
            $ids[$key] = $before->has($key) ? $key : strtolower((string) Str::uuid7());
            [$what, $contents] = $line['medicineId'] === null ? $this->typed($line, $i) : $this->ofList($medicines->get($line['medicineId']), $before, $i);
            try {
                $columns = DoseFields::columns($line);
            } catch (DoseFieldProblem $problem) {
                throw self::refused($i, $problem->field, $problem->why);
            }
            $continues = $line['continuesKey'] ?? null;
            if ($continues !== null && ! isset($ids[$continues])) {
                throw self::refused($i, 'continuesKey', 'continues_unknown');
            }
            $rows[] = [[
                ...$what, ...$columns,
                'id' => $ids[$key], 'version_id' => $version->id, 'route' => $line['route'], 'sort' => $i + 1,
                'instructions_bn' => $this->ownWords($line, $i), 'own_words_agree' => trim((string) ($line['ownWords'] ?? '')) !== '',
                'list_tag_snapshot' => 'O', 'continues_item_id' => $continues === null ? null : $ids[$continues],
                ...$this->priorPaper($doctor, $prescription, $line, $i),
            ], $contents];
        }

        PrescriptionWarning::query()->where('version_id', $version->id)->delete();
        PrescriptionItem::query()->where('version_id', $version->id)->delete();
        $tags = $this->tags($version->rule_set_id, $rows);
        foreach ($rows as [$row, $contents]) {
            $row['list_tag_snapshot'] = $tags[$row['id']];
            $item = new PrescriptionItem($row);
            $dose = DoseLine::of($item);
            $item->dose = $this->plan->marks($dose, 'en') ?? $this->plan->sentence($dose, 'en');
            $item->save();
            DB::table('prescription_item_ingredients')->insert(array_map(static fn (string $id): array => ['item_id' => $row['id'], 'version_id' => $version->id, 'ingredient_id' => $id], $contents));
        }
    }

    /**
     * @param  Collection<string, PrescriptionItem>  $before
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function ofList(?Medicine $medicine, Collection $before, int $i): array
    {
        // One that has left the list stays in the drafts that had it, and the checker says so.
        $isKept = $medicine !== null && $before->contains('medicine_id', $medicine->id);
        if ($medicine === null || $medicine->contents_closed_at === null || (! $medicine->is_active && ! $isKept)) {
            throw self::refused($i, 'medicineId', 'medicine_gone');
        }

        return [[
            'medicine_id' => $medicine->id, 'name_snapshot' => mb_strtoupper($medicine->brand_name), 'generic_snapshot' => $medicine->generic_name, 'strength' => $medicine->strength,
        ], array_values($medicine->ingredients->pluck('id')->map(strval(...))->all())];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function typed(array $line, int $i): array
    {
        $name = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) ($line['name'] ?? ''))));
        if (preg_match('/\A[!-~]+( [!-~]+)*\z/', $name) !== 1) {
            throw self::refused($i, 'name', 'name_in_latin');
        }
        $contents = Ingredient::query()->whereKey((array) ($line['contentIds'] ?? []))->orderBy('name')->get();
        if ($contents->isEmpty() || $contents->count() !== count(array_unique((array) $line['contentIds']))) {
            throw self::refused($i, 'contentIds', 'contents_missing');
        }

        return [[
            'medicine_id' => null, 'name_snapshot' => $name, 'generic_snapshot' => $contents->pluck('name')->implode(' + '),
            'strength' => trim((string) ($line['strength'] ?? '')) ?: null,
        ], array_values($contents->pluck('id')->map(strval(...))->all())];
    }

    /** @param  array<string, mixed>  $line */
    private function ownWords(array $line, int $i): ?string
    {
        $words = trim((string) ($line['ownWords'] ?? ''));
        if ($words === '') {
            return null;
        }

        return ($line['ownWordsAgree'] ?? false) === true ? $words : throw self::refused($i, 'ownWordsAgree', 'own_words_agree');
    }

    /**
     * An earlier prescription from outside, in the vault of this patient, that this doctor may open and has confirmed (RT-33).
     *
     * @param  array<string, mixed>  $line
     * @return array{prior_evidence_vault_item_id: string|null, prior_evidence_confirmed: bool}
     */
    private function priorPaper(User $doctor, Prescription $prescription, array $line, int $i): array
    {
        $id = $line['priorPaperId'] ?? null;
        if ($id === null) {
            return ['prior_evidence_vault_item_id' => null, 'prior_evidence_confirmed' => false];
        }
        $paper = VaultItem::query()->whereKey($id)->where('person_id', $prescription->person_id)->first();
        if ($paper === null || ! $this->papers->viewAsDoctor($doctor, $paper)->allowed()) {
            throw self::refused($i, 'priorPaperId', 'paper_gone');
        }

        return ['prior_evidence_vault_item_id' => $paper->id, 'prior_evidence_confirmed' => ($line['priorPaperSeen'] ?? false) === true];
    }

    /**
     * The strictest list each line stands on, for the reports. A line that may never be written is no list of its own here: it cannot be
     * signed, and the checker says why.
     *
     * @param  list<array{0: array<string, mixed>, 1: list<string>}>  $rows
     * @return array<string, string> id of the line => tag
     */
    private function tags(string $ruleSetId, array $rows): array
    {
        $strict = ['O' => 0, 'A' => 1, 'B1' => 2, 'B2' => 3];
        $names = Ingredient::query()->whereKey(array_unique(array_merge([], ...array_column($rows, 1))))->pluck('name', 'id');
        $byName = MedicineRule::query()->where('rule_set_id', $ruleSetId)->whereIn('generic_name', $names->values())->get(['generic_name', 'list_tag'])->groupBy('generic_name');
        $tags = [];
        foreach ($rows as [$row, $contents]) {
            $tag = 'O';
            foreach ($contents as $id) {
                foreach ($byName->get($names[$id] ?? '', []) as $rule) {
                    $tag = ($strict[$rule->list_tag] ?? 3) > $strict[$tag] ? (isset($strict[$rule->list_tag]) ? $rule->list_tag : 'B2') : $tag;
                }
            }
            $tags[(string) $row['id']] = $tag;
        }

        return $tags;
    }

    private static function refused(int $line, string $field, string $why): ValidationException
    {
        return ValidationException::withMessages(["lines.{$line}.{$field}" => [Words::get("rx_errors.{$why}")]]);
    }
}
