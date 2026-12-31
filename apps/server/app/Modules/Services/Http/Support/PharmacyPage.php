<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Areas\AreaTree;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GivePharmacyConsent;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Prescriptions\Support\PharmacyLine;
use App\Modules\Prescriptions\Support\PharmacyPaper;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\Pharmacies;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The props of `patient/services/pharmacy` (types/service-pages.d.ts, PA-62). It only shows; SendToPharmacy asks everything again. */
final class PharmacyPage
{
    public function __construct(
        private readonly PharmacyPapers $papers,
        private readonly OrderAccess $access,
        private readonly Pharmacies $pharmacies,
        private readonly GivePharmacyConsent $consent,
        private readonly AreaTree $areas,
        private readonly PersonNames $names,
    ) {}

    /** @return array<string, mixed> PharmacyOrderPage */
    public function props(User $user, string $prescriptionId, Request $request): array
    {
        [$paper, $basis] = $this->papers->toSend($user, $prescriptionId);
        $this->access->side($user, $paper->personId, isMedicine: true);
        $this->papers->logRead($paper, $basis);
        $locale = App::getLocale();
        $place = $this->place($request->query('upazila'), $paper->personId);
        $living = $this->pharmacies->living($paper->versionId);
        $why = match (true) {
            ! $paper->isValid => 'paper_ended',
            $living !== null => 'already_sent',
            $paper->lines === [] => 'no_medicine',
            ! $this->pharmacies->isOpen($locale) => 'closed',
            default => null,
        };

        return [
            'barName' => $basis === PersonBasis::Own ? null : $this->names->ofPerson($paper->personId),
            'paperUrl' => "/app/prescriptions/{$paper->prescriptionId}",
            'whyNot' => $why,
            'orderUrl' => $living === null ? null : PayAddress::orderPage($paper->personId, $living->id),
            'versionId' => $paper->versionId,
            'medicines' => $this->medicines($paper, $locale),
            'deliveredOn' => $this->pharmacies->deliveredOn($paper->versionId)?->utc()->format('Y-m-d\TH:i:s\Z'),
            'upazilaId' => $place,
            'places' => ConsentPages::areas($locale),
            'pharmacies' => $why !== null || $place === null ? null
                : array_values($this->pharmacies->near($place)->map(static fn (Partner $one): array => ['id' => $one->id, 'name' => $one->name, 'address' => $one->address])->all()),
            'text' => $this->text($locale),
            'url' => "/app/prescriptions/{$paper->prescriptionId}/pharmacy",
            // One per page that was opened: a second tap on it finds the order of the first (SendToPharmacy).
            'formId' => (string) Str::uuid7(),
        ];
    }

    /** @return list<array{id: string, name: string, contents: string, dose: string}> */
    private function medicines(PharmacyPaper $paper, string $locale): array
    {
        return array_map(static fn (PharmacyLine $line): array => ['id' => $line->itemId, 'name' => $line->name, 'contents' => $line->contents,
            'dose' => $locale === 'en' ? $line->sentenceEn : $line->sentenceBn], $paper->lines);
    }

    /** @return array<string, mixed>|null AccountConsentText */
    private function text(string $locale): ?array
    {
        $text = $this->consent->text($locale);

        return $text === null ? null : ConsentPages::documents(new Collection([(string) $text->key => $text]))[0];
    }

    /** What was chosen on the page, else where the person lives; null: neither is an upazila. */
    private function place(mixed $chosen, string $personId): ?string
    {
        $id = is_string($chosen) ? $chosen : DB::table('persons')->where('id', $personId)->value('upazila_id');

        return $id === null ? null : $this->areas->findUpazila((string) $id)?->upazila->id;
    }
}
