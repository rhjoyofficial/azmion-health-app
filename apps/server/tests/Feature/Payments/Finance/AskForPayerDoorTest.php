<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\HandRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/* The page of one booking gives support a door to write down "the patient wants money back" (plan-WP-13 decision 26), or none. */

beforeEach(function (): void {
    Pay::boot();
    $this->support = OfficeFixtures::office(['OPS'], 'Cem Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    /** What the page of this booking says to the one who is signed in. */
    $this->door = function (): ?string {
        app()->forgetScopedInstances();
        $page = json_decode((string) json_encode(OfficeFixtures::visit("/admin/bookings/{$this->booking->id}")->assertOk()->viewData('page')), true);
        expect($page['props'])->toHaveKey('askRefundUrl');

        return $page['props']['askRefundUrl'];
    };
    Back::signIn($this->support, stepUp: false);
});

it('is there for a paid consult, and leads to the request', function (): void {
    $basket = Pay::paid($this->user, $this->booking->id)->checkout_id;
    $url = ($this->door)();
    expect($url)->toBe("/admin/money/checkouts/{$basket}/refund-request");
    Back::write((string) $url, ['reason' => 'The patient called: the line broke.'], "/admin/bookings/{$this->booking->id}")->assertRedirect("/admin/bookings/{$this->booking->id}")->assertSessionHasNoErrors();
    expect(RefundRequest::query()->sole()->asked_by)->toBe($this->support->id)
        // One is open: a second one has no place.
        ->and(($this->door)())->toBeNull();
});

it('is not there', function (string $when): void {
    if ($when !== 'nothing was paid') {
        Pay::paid($this->user, $this->booking->id);
    }
    match ($when) {
        'nothing was paid' => null,
        // Finance reads the page, and answers requests: it writes none.
        'finance looks' => Back::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'), stepUp: false),
        'all of it went back' => app(RefundByHand::class)->handle(OfficeFixtures::office(['FIN'], 'Ann Office'), new HandRefund(Checkout::query()->sole()->id, 'admin', 'All of it goes back.', null, true, 500)),
        'the payer is the colleague' => Pay::samePhone($this->support, $this->user),
        'the colleague cares for the patient' => Pay::samePhone($this->support, BookingFixtures::caregiver($this->person, ['bookings'])),
    };
    expect(($this->door)())->toBeNull();
})->with(['nothing was paid', 'finance looks', 'all of it went back', 'the payer is the colleague', 'the colleague cares for the patient']);
