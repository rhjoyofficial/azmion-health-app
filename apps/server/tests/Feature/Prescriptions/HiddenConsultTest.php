<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\UnhideItem;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\NoticedPrescriptions;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ActingFor;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * A hidden consult hides its prescriptions (decision of 31 Dec 2026, plan-WP-08 decision 18 and plan-WP-17 decision 17): whoever may not know
 * of the consult learns nothing of it from the paper that came out of it, on no page, in no notice and in no list. The person and the
 * managers of the family see everything, with the mark.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    config(['app.url' => 'http://localhost']);
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    Papers::maker();
    [$this->owner, $this->person] = PeopleFixtures::patient();
    $this->sign = function (string $content = 'paracetamol'): Prescription {
        [$this->consult, $this->doctor] = RxFixtures::writing(person: $this->person);

        return RxFixtures::signed($this->consult, $content);
    };
    $this->hide = function (string $consultId, ?User $from = null): PrivacyRule {
        $rule = PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $consultId, 'hidden_from_user_id' => $from?->id]);
        app()->forgetScopedInstances();

        return $rule;
    };
    $this->reader = fn (string $kind): User => match ($kind) {
        'caregiver' => ActingFor::asCaregiver($this->person, ['vault_all', 'prescriptions']),
        'adult with a share' => (function (): User {
            [$user, $record] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
            PeopleFixtures::adult(PeopleFixtures::group($this->person), $record, manages: false);
            PeopleFixtures::share($this->person, $user, ['vault_all', 'prescriptions']);

            return $user;
        })(),
    };
    $this->told = fn (User $who, string $key): int => Notification::query()->where('user_id', $who->id)->where('template_key', $key)->count();
    /** What this reader gets of a prescription at every door. */
    $this->doors = function (User $who, Prescription $paper): array {
        PeopleFixtures::web($who);
        $list = PeopleFixtures::page("/app/people/{$this->person->id}/prescriptions")[1]['prescriptions']['data'];
        $timeline = PeopleFixtures::page("/app/people/{$this->person->id}/vault/timeline")[1]['entries']['data'];

        return [
            'list' => in_array($paper->id, array_column($list, 'id'), true),
            'page' => PeopleFixtures::visit("/app/prescriptions/{$paper->id}")->status(),
            'pdf' => PeopleFixtures::visit("/app/prescriptions/{$paper->id}/versions/1")->status(),
            'timeline' => in_array("line of {$paper->id}", array_column($timeline, 'title'), true),
            'notice' => app(NoticedPrescriptions::class)->of($who, [$paper->id]) === [$paper->id],
        ];
    };
    // The signature writes the line; here it gets a name that can be found.
    $this->line = fn (Prescription $paper): int => TimelineEntry::query()->where('ref_type', 'prescription')->where('ref_id', $paper->id)->update(['title' => "line of {$paper->id}"]);
});

afterEach(fn () => Papers::cleanBucket());

const HIDDEN_CONSULT_OPEN = ['list' => true, 'page' => 200, 'pdf' => 200, 'timeline' => true, 'notice' => true];

const HIDDEN_CONSULT_SHUT = ['list' => false, 'page' => 404, 'pdf' => 404, 'timeline' => false, 'notice' => false];

it('hides the prescription at every door, from everybody or from this one, and shows it again with the consult', function (string $kind, bool $fromAll): void {
    $reader = ($this->reader)($kind);
    $paper = ($this->sign)();
    $other = ($this->sign)('loratadine');
    ($this->line)($paper);
    ($this->line)($other);
    expect(($this->doors)($reader, $paper))->toBe(HIDDEN_CONSULT_OPEN);

    $rule = ($this->hide)($paper->consult_id, $fromAll ? null : $reader);
    expect(($this->doors)($reader, $paper))->toBe(HIDDEN_CONSULT_SHUT)->and(($this->doors)($reader, $other))->toBe(HIDDEN_CONSULT_OPEN)
        ->and(($this->doors)($this->owner, $paper))->toBe(HIDDEN_CONSULT_OPEN);

    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    });
    app(UnhideItem::class)->handle($this->owner, $this->person->id, $rule->id);
    app()->forgetScopedInstances();
    expect(($this->doors)($reader, $paper))->toBe(HIDDEN_CONSULT_OPEN);
})->with(['caregiver', 'adult with a share'])->with(['from everybody' => [true], 'from this one' => [false]]);

it('stays open for one from whom it is not hidden', function (): void {
    $paper = ($this->sign)();
    ($this->line)($paper);
    [$caregiver, $adult] = [($this->reader)('caregiver'), ($this->reader)('adult with a share')];
    ($this->hide)($paper->consult_id, $adult);

    expect(($this->doors)($caregiver, $paper))->toBe(HIDDEN_CONSULT_OPEN)->and(($this->doors)($adult, $paper))->toBe(HIDDEN_CONSULT_SHUT);
});

it('sends no notice of a new prescription out of a hidden consult, except to the own side', function (): void {
    $caregiver = ($this->reader)('caregiver');
    [$consult] = RxFixtures::writing(person: $this->person);
    ($this->hide)($consult->id);
    RxFixtures::signed($consult);

    expect([($this->told)($this->owner, 'prescription.signed'), ($this->told)($caregiver, 'prescription.signed')])->toBe([1, 0]);
});

it('keeps the note about two medicines from a caregiver who may not know of the other one, and the doctor learns nothing', function (): void {
    $caregiver = ($this->reader)('caregiver');
    $secret = ($this->sign)();
    ($this->hide)($secret->consult_id);
    $paper = ($this->sign)();

    $note = PrescriptionPrivateConflict::query()->sole();
    expect($note->serious)->toBeTrue()->and(DB::table('prescription_items')->where('id', $note->hidden_item_id)->value('version_id'))->toBe($secret->current_version_id)
        ->and([($this->told)($this->owner, 'prescription.note'), ($this->told)($caregiver, 'prescription.note')])->toBe([1, 0])
        ->and(RxFixtures::check(PrescriptionVersion::query()->findOrFail($paper->current_version_id))->toAnswer())->toBe([]);
    $notes = function (User $who) use ($paper): int {
        PeopleFixtures::web($who);

        return count(PeopleFixtures::page("/app/prescriptions/{$paper->id}")[1]['notes']);
    };
    expect([$notes($this->owner), $notes($caregiver)])->toBe([1, 0]);
});

it('gives one answer for the prescription and for its paper in the records, however it is asked, and the mark to the own side alone', function (): void {
    $caregiver = ($this->reader)('caregiver');
    $paper = ($this->sign)();
    $open = ($this->sign)('loratadine');
    $inRecords = fn (Prescription $of): VaultItem => VaultItem::query()->where('prescription_version_id', $of->current_version_id)->sole();
    ($this->hide)($paper->consult_id, $caregiver);
    // A rule for a consult that nobody has: the id is the one of the open prescription, and it hides nothing.
    ($this->hide)($open->id, $caregiver);
    $filter = app(PrivacyFilter::class);

    foreach (['prescription' => [Prescription::class, $paper->id, $open->id], 'vault_item' => [VaultItem::class, $inRecords($paper)->id, $inRecords($open)->id]] as $type => [$model, $hidden, $shown]) {
        $scope = static fn (User $who): array => $model::query()->withoutHiddenFor($who, test()->person->id)->whereKey([$hidden, $shown])->pluck('id')->sort()->values()->all();
        $both = collect([$hidden, $shown])->sort()->values()->all();

        expect($filter->hiddenIds($caregiver, $this->person->id, $type))->toBe([$hidden], $type)
            ->and($filter->hides($caregiver, $this->person->id, $type, strtoupper($hidden)))->toBeTrue($type)
            ->and($filter->hidesMany([[$caregiver, $this->person->id, $hidden], [$caregiver, $this->person->id, $shown], [$this->owner, $this->person->id, $hidden]], $type))->toBe([true, false, false], $type)
            ->and($scope($caregiver))->toBe([$shown], $type)->and($scope($this->owner))->toBe($both, $type)
            ->and($filter->markedIds($this->owner, $this->person->id, $type))->toBe([$hidden], $type)
            ->and($filter->markedIds($caregiver, $this->person->id, $type))->toBe([], $type);
    }
    expect($filter->hiddenFromDoctor($caregiver->id, $this->person->id, HiddenItemType::Prescription))->toBe([$paper->id])
        ->and(fn () => $filter->hiddenIds(PeopleFixtures::patient('A Stranger')[0], $this->person->id, 'prescription'))->toThrow(NotFoundHttpException::class);
});

it('goes from the paper in the records on to the prescription, and is the 404 of an unknown paper when the consult is hidden', function (string $kind): void {
    $reader = ($this->reader)($kind);
    $paper = ($this->sign)();
    $item = VaultItem::query()->where('prescription_version_id', $paper->current_version_id)->sole();
    $open = function (User $who) use ($item): array {
        PeopleFixtures::web($who);
        $answer = PeopleFixtures::visit("/app/people/{$this->person->id}/vault/items/{$item->id}");

        return [$answer->status(), $answer->isRedirect() ? parse_url((string) $answer->headers->get('Location'), PHP_URL_PATH) : null];
    };
    $goesOn = [302, "/app/prescriptions/{$paper->id}"];
    expect($open($reader))->toBe($goesOn)->and($open($this->owner))->toBe($goesOn);

    ($this->hide)($paper->consult_id);
    expect($open($reader))->toBe([404, null])->and($open($this->owner))->toBe($goesOn);
})->with(['caregiver', 'adult with a share']);

it('asks no query more for a long list of notices', function (): void {
    $caregiver = ($this->reader)('caregiver');
    $papers = [($this->sign)(), ($this->sign)('loratadine')];
    ($this->hide)($papers[0]->consult_id);
    $queries = function (array $of) use ($caregiver): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(PrivacyFilter::class)->hidesMany(array_map(fn (Prescription $one): array => [$caregiver, $this->person->id, $one->id], $of), 'prescription');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries($papers))->toBe($queries([$papers[0]]));
});

it('changes nothing for a pharmacy that holds the paper', function (): void {
    $paper = ($this->sign)();
    ($this->hide)($paper->consult_id);
    auth()->logout();
    $this->flushSession();

    $this->get("/en/rx/{$paper->qr_token}/1")->assertOk()->assertSeeText('GENUINE');
});
