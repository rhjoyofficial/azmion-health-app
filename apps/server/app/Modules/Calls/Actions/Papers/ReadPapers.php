<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Papers;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\SentPaper;
use App\Modules\Vault\Support\ConsultPaper;
use App\Modules\Vault\Support\ConsultPapers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The papers sent beside a consult that this reader may see (plan-WP-16 decision 19), the newest first and 50 at most, a guest's since
 * their own yes. The one place that decides it, for the list and for each picture.
 *
 * What was deleted from the record is gone for everybody: its line stays, without the paper. What the person hid is not there at all for
 * anybody but the patient and a manager of the family.
 *
 * PrivacyFilter cannot be asked: it answers for the people around a person, and a doctor or a guest is none of them.
 */
final class ReadPapers
{
    public const int PAGE = 50;

    public function __construct(private readonly BesideTheCall $beside, private readonly ConsultPapers $record) {}

    /**
     * @param  string|null  $fileId  only the paper with this file
     * @return list<SentPaper>
     */
    public function handle(User $reader, Consult $consult, CallRole $role, ?string $fileId = null): array
    {
        if (! $this->beside->mayRead($consult, $role)) {
            return [];
        }
        $since = $this->beside->since($reader, $consult, $role);
        $lines = CallMessage::query()->where('consult_id', $consult->id)->whereNotNull('file_id')
            ->when($fileId !== null, fn ($asked) => $asked->where('file_id', $fileId))
            ->when($since !== null, fn ($asked) => $asked->where('sent_at', '>=', $since?->format('Y-m-d H:i:s.uP')))
            ->orderByDesc('sent_at')->orderByDesc('id')->get();
        $items = $this->record->withFiles($consult->id, $consult->person_id, array_values($lines->pluck('file_id')->all()));
        $hidden = in_array($role, [CallRole::Patient, CallRole::Guardian], true) ? [] : $this->hiddenFrom($reader, $consult, array_values(array_map(static fn (ConsultPaper $item): string => $item->id, $items)));

        $papers = [];
        foreach ($lines as $line) {
            $item = $items[$line->file_id] ?? null;
            if ($item === null || $item->isDeleted) {
                $papers[] = new SentPaper($line, null);
            } elseif ($item->isShown && ! in_array($item->id, $hidden, true)) {
                $papers[] = new SentPaper($line, $item);
            }
        }

        return array_slice($papers, 0, self::PAGE);
    }

    /**
     * @param  list<string>  $itemIds
     * @return array<int, mixed>
     */
    private function hiddenFrom(User $reader, Consult $consult, array $itemIds): array
    {
        return DB::table('privacy_rules')->where('person_id', $consult->person_id)->where('item_type', HiddenItemType::VaultItem->value)->whereIn('item_id', $itemIds)
            ->where(static fn (Builder $whom) => $whom->whereNull('hidden_from_user_id')->orWhere('hidden_from_user_id', $reader->id))->pluck('item_id')->all();
    }
}
