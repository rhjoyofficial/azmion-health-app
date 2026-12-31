<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Jobs\EndUnpaidOrdersJob;
use App\Modules\Services\Jobs\SilentPartnersJob;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OfferLine;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\PharmacyFixtures as Rx;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * Medicines of a prescription at a pharmacy (plan-WP-22 decisions 3, 4, 5, 7 and 11): with a yes for exactly this order, only the medicines
 * that were chosen, a price from the pharmacy and never more than the doctor wrote, and after the end nothing of it for the pharmacy.
 */

beforeEach(function (): void {
    $this->clock = Rx::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->pharmacy = Rx::pharmacy($this->person);
    $this->desk = Svc::partnerLogin($this->pharmacy);
    [$this->paper, $this->doctor] = Rx::paper($this->person);
    $this->items = Rx::items((string) $this->paper->current_version_id);
    $this->url = "/app/prescriptions/{$this->paper->id}/pharmacy";
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return array<string, mixed> */
function pharm22_page(string $url, string $is): array
{
    [$component, $props] = PeopleFixtures::page($url);
    expect($component)->toBe($is)->and(ServicePagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

/** @return array<string, mixed> the page of the pharmacy */
function pharm22_desk(ServiceOrder $order): array
{
    OfficeFixtures::signIn(test()->desk);

    return pharm22_page("/admin/partner/orders/{$order->id}", 'admin/partner/show');
}

/** The word of the refusal, or the status. */
function pharm22_try(Closure $do): string
{
    app()->forgetScopedInstances();
    try {
        return $do()->status;
    } catch (ServiceProblem $problem) {
        return $problem->problem;
    }
}

it('goes from the paper to the pharmacy, back with a price, and to the door', function (): void {
    PeopleFixtures::web($this->user);
    expect(PeopleFixtures::page("/app/prescriptions/{$this->paper->id}")[1]['pharmacyUrl'])->toBe($this->url);
    $page = pharm22_page($this->url, 'patient/services/pharmacy');
    expect([$page['whyNot'], array_column($page['medicines'], 'id'), array_column($page['pharmacies'], 'name'), $page['text']['key'], $page['deliveredOn']])
        ->toBe([null, $this->items, ['Green Pharmacy'], 'pharmacy_send', null]);

    $answer = PeopleFixtures::form('post', $this->url, ['version_id' => $page['versionId'], 'partner_id' => $this->pharmacy->id, 'item_ids' => array_slice($this->items, 0, 2),
        'upazila_id' => $this->person->upazila_id, 'address' => Rx::ADDRESS, 'agree' => true, 'text_version' => $page['text']['version'], 'text_locale' => $page['text']['locale'],
        'form_id' => $page['formId']], $this->url);
    $order = ServiceOrder::query()->sole();
    $answer->assertStatus(303)->assertRedirect("/app/people/{$this->person->id}/orders/{$order->id}");
    expect([$order->kind, $order->status, $order->total_taka, $order->priced_at, $order->sent_at === null])->toBe(['medicine', 'requested', 0, null, false]);
    $yes = DB::table('consent_records')->where('id', $order->consent_record_id)->sole();
    expect([$yes->context, $yes->target_type, $yes->target_id, $yes->person_id, $yes->action])->toBe(['pharmacy_send', 'service_order', $order->id, $this->person->id, 'given'])
        ->and(DB::table('prescription_shares')->where('service_order_id', $order->id)->where('partner_id', $this->pharmacy->id)->where('version_id', $this->paper->current_version_id)->count())->toBe(1);

    $mine = pharm22_page("/app/people/{$this->person->id}/orders/{$order->id}", 'patient/orders/show');
    expect([$mine['order']['totalTaka'], $mine['payPageUrl'], $mine['order']['answerBy'] === null, array_column($mine['lines'], 'taka')])->toBe([null, null, false, [null, null]]);

    $desk = pharm22_desk($order);
    expect([$desk['actions']['accept'], $desk['actions']['offer'], array_column($desk['medicine']['lines'], 'most'), $desk['medicine']['isValid']])
        ->toBe([null, "/admin/partner/orders/{$order->id}/offer", [10, 10], true]);
    OfficeFixtures::post("/admin/partner/orders/{$order->id}/offer", ['lines' => [
        ['id' => $desk['medicine']['lines'][0]['id'], 'has' => true, 'pieces' => 6, 'taka' => 90],
        ['id' => $desk['medicine']['lines'][1]['id'], 'has' => false],
    ]], "/admin/partner/orders/{$order->id}")->assertRedirect("/admin/partner/orders/{$order->id}");
    $order->refresh();
    expect([$order->total_taka, $order->priced_at === null, $order->pay_by?->equalTo($this->clock->now()->addMinutes(720))])->toBe([90, false, true]);

    PeopleFixtures::web($this->user);
    $mine = pharm22_page("/app/people/{$this->person->id}/orders/{$order->id}", 'patient/orders/show');
    expect([$mine['payPageUrl'] === null, array_column($mine['lines'], 'isAvailable'), array_column($mine['lines'], 'taka'), array_column($mine['lines'], 'pieces')])
        ->toBe([false, [true, false], [90, null], [6, null]]);

    Svc::paid($this->user, $order->id, 90);
    expect($order->refresh()->status)->toBe('accepted')->and($order->partner_share_taka)->toBe(81);
    foreach (['packed', 'on-the-way', 'complete'] as $step) {
        OfficeFixtures::signIn($this->desk);
        OfficeFixtures::post("/admin/partner/orders/{$order->id}/{$step}", [], "/admin/partner/orders/{$order->id}")->assertRedirect("/admin/partner/orders/{$order->id}");
    }
    expect($order->refresh()->status)->toBe('completed');

    PeopleFixtures::web($this->user);
    $again = pharm22_page($this->url, 'patient/services/pharmacy');
    expect([$again['whyNot'], $again['deliveredOn'] === null])->toBe([null, false]);
    $second = Rx::sent($this->user, $this->paper, $this->pharmacy);
    expect(pharm22_desk($second)['medicine']['deliveredOn'])->not->toBeNull();
});

it('shows the pharmacy the medicines of this order and not one word more of the paper', function (): void {
    $order = Rx::sent($this->user, $this->paper, $this->pharmacy, ['itemIds' => [$this->items[1]]]);
    $page = pharm22_desk($order);
    $all = mb_strtolower((string) json_encode($page));

    expect($page['medicine']['lines'])->toHaveCount(1)->and($all)->toContain('amoxicillin')->not->toContain('paracetamol')->not->toContain('salbutamol')
        ->not->toContain('fever')->not->toContain($this->paper->id)->not->toContain((string) $this->paper->current_version_id)->not->toContain(mb_strtolower($this->paper->number))
        ->and($page['patient']['name'])->toBe($this->person->display_name)
        ->and($page['contact']['address'])->toBe(Rx::ADDRESS);
    // Neither the contents nor the names of the other two.
    $names = array_column(app(PharmacyPapers::class)->ofVersion((string) $this->paper->current_version_id)->lines, 'name', 'itemId');
    expect($names)->toHaveCount(3)->and($all)->toContain(mb_strtolower($names[$this->items[1]]))
        ->not->toContain(mb_strtolower($names[$this->items[0]]))->not->toContain(mb_strtolower($names[$this->items[2]]));
    pharm22_desk($order);
    expect(DB::table('access_logs')->where('basis', 'partner_order')->where('person_id', $this->person->id)->where('subject_id', $order->id)->count())->toBe(2);
});

it('takes everything of the patient from the pharmacy with the end of the order', function (Closure $end): void {
    $order = Rx::paid($this->user, $this->desk, $this->paper, $this->pharmacy);
    $end->call($this, $order);
    $page = pharm22_desk($order);
    $all = mb_strtolower((string) json_encode($page));

    expect([$page['patient'], $page['contact'], $page['medicine'], $page['lines']])->toBe([null, null, null, []])
        ->and($all)->not->toContain('paracetamol')->not->toContain(mb_strtolower((string) $this->person->display_name))->not->toContain('house 7');
})->with([
    'delivered' => [function (ServiceOrder $order): void {
        foreach (['packed', 'onTheWay', 'complete'] as $step) {
            app(WorkOnOrder::class)->{$step}($this->desk, $order->id);
        }
    }],
    'left by the patient' => [function (ServiceOrder $order): void {
        app(CancelOrder::class)->handle($this->user, $order->id);
    }],
]);

it('gives another pharmacy the 404 of an order that does not exist', function (): void {
    $order = Rx::sent($this->user, $this->paper, $this->pharmacy);
    $other = Svc::partnerLogin(Rx::pharmacy($this->person, ['name' => 'Other Pharmacy']));
    OfficeFixtures::signIn($other);
    PeopleFixtures::visit("/admin/partner/orders/{$order->id}")->assertNotFound();
    foreach (['offer' => ['lines' => [['id' => Rx::lines($order)[0], 'has' => false]]], 'packed' => [], 'on-the-way' => []] as $step => $data) {
        OfficeFixtures::post("/admin/partner/orders/{$order->id}/{$step}", $data)->assertNotFound();
    }
});

it('takes the yes only from the person or who manages the family', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'prescriptions', 'payments']);
    [$stranger] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    foreach ([$caregiver, $stranger] as $login) {
        PeopleFixtures::web($login);
        PeopleFixtures::visit($this->url)->assertNotFound();
        app()->forgetScopedInstances();
        expect(fn () => Rx::sent($login, $this->paper, $this->pharmacy))->toThrow(NotFoundHttpException::class);
    }
    expect(ServiceOrder::query()->count())->toBe(0)->and(DB::table('consent_records')->where('context', 'pharmacy_send')->count())->toBe(0);
    PeopleFixtures::web($caregiver);
    expect(PeopleFixtures::page("/app/prescriptions/{$this->paper->id}")[1]['pharmacyUrl'])->toBeNull();
});

it('sends nothing when it may not', function (Closure $before, string $why, array $values = []): void {
    $values = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value->call($this) : $value, $values);
    $before->call($this);
    $orders = ServiceOrder::query()->count();

    expect(pharm22_try(fn () => Rx::sent($this->user, $this->paper, $this->pharmacy, $values)))->toBe($why)
        ->and(ServiceOrder::query()->count())->toBe($orders);
})->with([
    'the kind is closed' => [fn () => Svc::setting('services.enabled_kinds', ['lab_walk_in']), 'kind_closed'],
    'no released text' => [fn () => DB::table('consent_documents')->where('key', 'pharmacy_send')->update(['status' => 'retired']), 'kind_closed'],
    'it is at a pharmacy already' => [fn () => Rx::sent($this->user, $this->paper, $this->pharmacy), 'already_sent'],
    'the pharmacy is paused' => [fn () => $this->pharmacy->update(['status' => 'paused']), 'pharmacy_gone'],
    'a lab' => [fn () => null, 'pharmacy_gone', ['partnerId' => fn (): string => Svc::lab(['areas_served' => [$this->person->upazila_id]])->id]],
    'a medicine of another paper' => [fn () => null, 'paper_changed', ['itemIds' => fn (): array => [$this->items[0], (string) Str::uuid7()]]],
    'another version' => [fn () => null, 'paper_changed', ['versionId' => fn (): string => (string) Str::uuid7()]],
    'a cancelled paper' => [fn () => Rx::cancelled($this->doctor, $this->paper), 'paper_changed'],
]);

it('keeps the number of open medicine orders of one person small', function (): void {
    Svc::setting('services.medicine_orders_open_max', 1);
    Rx::sent($this->user, $this->paper, $this->pharmacy);
    [$second] = Rx::paper($this->person, isSecond: true);

    expect(pharm22_try(fn () => Rx::sent($this->user, $second, $this->pharmacy)))->toBe('too_many_open');
});

it('finds the order of the first tap with the second', function (): void {
    $form = (string) Str::uuid7();
    $first = Rx::sent($this->user, $this->paper, $this->pharmacy, ['formId' => $form]);

    expect(Rx::sent($this->user, $this->paper, $this->pharmacy, ['formId' => $form])->id)->toBe($first->id)
        ->and(DB::table('consent_records')->where('context', 'pharmacy_send')->count())->toBe(1);
});

it('refuses an offer that is not complete, too much or empty, and changes nothing', function (Closure $answers, string $why): void {
    $order = Rx::sent($this->user, $this->paper, $this->pharmacy);
    $given = $answers($order);

    expect(pharm22_try(fn () => app(OfferPrice::class)->handle($this->desk, $order->id, $given)))->toBe($why)
        ->and($order->refresh()->priced_at)->toBeNull()->and($order->items()->whereNotNull('is_available')->count())->toBe(0);
})->with([
    'more than prescribed' => [fn (ServiceOrder $order): array => Rx::answers($order, [0 => new OfferLine(true, 11, 120)]), 'too_many_pieces'],
    'no number' => [fn (ServiceOrder $order): array => Rx::answers($order, [0 => new OfferLine(true, null, 120)]), 'too_many_pieces'],
    'a number for a syrup' => [fn (ServiceOrder $order): array => Rx::answers($order, [2 => new OfferLine(true, 3, 50)]), 'too_many_pieces'],
    'one line is missing' => [fn (ServiceOrder $order): array => array_slice(Rx::answers($order), 1), 'offer_incomplete'],
    'a line that is not in the order' => [fn (ServiceOrder $order): array => [...array_slice(Rx::answers($order), 1), (string) Str::uuid7() => new OfferLine(true, 1, 1)], 'offer_incomplete'],
    'nothing is there' => [fn (ServiceOrder $order): array => Rx::answers($order, array_fill(0, 3, new OfferLine(false))), 'nothing_offered'],
]);

it('fixes the price with the first offer', function (): void {
    $order = Rx::priced($this->desk, Rx::sent($this->user, $this->paper, $this->pharmacy));

    expect($order->total_taka)->toBe(250)
        ->and(pharm22_try(fn () => app(OfferPrice::class)->handle($this->desk, $order->id, Rx::answers($order, [0 => new OfferLine(true, 10, 1)]))))->toBe('changed_meanwhile')
        ->and(pharm22_try(fn () => app(AnswerOrder::class)->accept($this->desk, $order->id)))->toBe('price_first')
        ->and($order->refresh()->total_taka)->toBe(250);
});

it('takes no step before its time', function (): void {
    $order = Rx::priced($this->desk, Rx::sent($this->user, $this->paper, $this->pharmacy));
    $work = app(WorkOnOrder::class);
    expect(pharm22_try(fn () => $work->packed($this->desk, $order->id)))->toBe('changed_meanwhile');

    Svc::paid($this->user, $order->id, $order->total_taka);
    expect(pharm22_try(fn () => $work->onTheWay($this->desk, $order->id)))->toBe('changed_meanwhile')
        ->and(pharm22_try(fn () => $work->packed($this->desk, $order->id)))->toBe('in_progress')
        ->and(pharm22_try(fn () => $work->complete($this->desk, $order->id)))->toBe('not_on_the_way');

    $lab = Svc::lab();
    $test = Svc::sent($this->user, $this->person->id, $lab);
    $desk = Svc::partnerLogin($lab);
    app(AnswerOrder::class)->accept($desk, $test->id);
    expect(pharm22_try(fn () => $work->packed($desk, $test->id)))->toBe('no_parcel');
});

it('ends an offer that nobody pays, and an order that no pharmacy answers', function (): void {
    $order = Rx::priced($this->desk, Rx::sent($this->user, $this->paper, $this->pharmacy));
    // The patient is waited for, not the pharmacy.
    $this->clock->advance('11 hours');
    app()->call([new SilentPartnersJob, 'handle']);
    app()->call([new EndUnpaidOrdersJob, 'handle']);
    expect($order->refresh()->status)->toBe('requested');
    // The clock of this test has parts of a second, and a query knows whole ones.
    $this->clock->advance('1 hour 1 second');
    app()->call([new EndUnpaidOrdersJob, 'handle']);
    expect($order->refresh()->status)->toBe('cancelled')->and($order->refund_bp)->toBeNull();

    $second = Rx::sent($this->user, $this->paper, $this->pharmacy);
    $this->clock->advance('24 hours 1 second');
    app()->forgetScopedInstances();
    app()->call([new SilentPartnersJob, 'handle']);
    expect($second->refresh()->status)->toBe('cancelled');
});

it('tells both sides, without a word about the medicines', function (): void {
    $order = Rx::paid($this->user, $this->desk, $this->paper, $this->pharmacy);
    $told = fn (string $user): array => Notification::query()->where('user_id', $user)->where('template_key', 'like', 'order.%')->orderBy('created_at')->orderBy('id')->pluck('template_key')->all();

    expect($told($this->user->id))->toBe(['order.priced'])->and($told($this->desk->id))->toBe(['order.came_in', 'order.paid']);
    foreach (Notification::query()->where('template_key', 'like', 'order.%')->get() as $notice) {
        expect(mb_strtolower($notice->title.' '.$notice->body_enc))->not->toContain('paracetamol')->not->toContain('amoxicillin')->not->toContain('250');
    }
});
