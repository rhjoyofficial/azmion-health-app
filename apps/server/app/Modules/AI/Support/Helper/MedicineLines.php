<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\MedicineExplanation;
use App\Modules\Prescriptions\Reads\OwnMedicines;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a line about a medicine of a prescription says to this reader, now. A right can end after a line was written (the leave of a
 * caregiver, a prescription that is hidden), so the stored words are neutral and the name and the text come through OwnMedicines at each
 * reading. No right: the neutral words, also for the reader's own question.
 */
final readonly class MedicineLines
{
    public function __construct(private OwnMedicines $medicines) {}

    /**
     * @param  Collection<int, AiChatMessage>  $lines
     * @return array<string, array{kind: 'question'|'medicine'|'which_medicine', text: string, content: string|null}> by id of the line, only lines about a medicine
     */
    public function of(User $reader, AiChatSession $talk, Collection $lines): array
    {
        $lines = $lines->whereNotNull('prescription_item_id');
        if ($lines->isEmpty()) {
            return [];
        }
        $names = $this->medicines->names($reader, $talk->person_id, array_values($lines->pluck('prescription_item_id')->unique()->all()));
        $texts = MedicineExplanation::query()->whereKey($lines->pluck('source_id')->filter()->unique()->all())->get()->keyBy('id');
        $contents = DB::table('ingredients')->whereIn('id', $texts->pluck('ingredient_id'))->pluck('name', 'id');
        $language = HelperReplies::language($reader->id);
        $shown = [];
        foreach ($lines as $line) {
            $name = $names[$line->prescription_item_id] ?? null;
            $text = $texts->get($line->source_id);
            $shown[$line->id] = match (true) {
                $name === null => ['kind' => $line->role === 'user' ? 'question' : 'medicine', 'text' => HelperReplies::aMedicine($reader->id), 'content' => null],
                // A press stands there with the name, a question with the words of the person.
                $line->role === 'user' => ['kind' => 'question', 'text' => $line->capability === HelperReplies::MEDICINE ? $name : $line->body_enc, 'content' => null],
                $text === null => ['kind' => 'which_medicine', 'text' => HelperReplies::whichMedicineWords($reader->id), 'content' => null],
                default => ['kind' => 'medicine', 'text' => $text->{"used_for_{$language}"}."\n\n".$text->{"cautions_{$language}"}, 'content' => $contents[$text->ingredient_id] ?? null],
            };
        }

        return $shown;
    }

    /** What a doctor gets of a line: the words the person wrote. A pressed medicine goes without its name, and so does a question they may not read any more. */
    public function toSend(User $reader, AiChatSession $talk, AiChatMessage $line): string
    {
        if ($line->prescription_item_id === null || $line->capability === HelperReplies::MEDICINE) {
            return $line->body_enc;
        }

        return $this->of($reader, $talk, new Collection([$line]))[$line->id]['text'];
    }
}
