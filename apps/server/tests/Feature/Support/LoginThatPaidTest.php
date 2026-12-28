<?php

declare(strict_types=1);

use App\Core\Notify\MessageAbout;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Support\Messages\LoginThatPaid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* Who paid, asked for a whole page of notices at once (plan-WP-15 decisions 8 and 16): the answer of the single question, for each. */

beforeEach(function (): void {
    FlowsFixtures::boot();
    [$this->payer, $this->person] = PeopleFixtures::patient();
    [$this->other, $otherPerson] = PeopleFixtures::patient('Karim Uddin');
    $checkout = fn ($person, $payer): MessageAbout => new MessageAbout('checkout', Checkout::factory()->create(['person_id' => $person->id, 'payer_user_id' => $payer->id])->id);
    $this->things = [
        $checkout($this->person, $this->payer),
        $checkout($this->person, $this->payer),
        // Paid by somebody else for the same person, and by the payer for somebody else.
        $checkout($this->person, $this->other),
        $checkout($otherPerson, $this->payer),
        new MessageAbout('patient_due', PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->payer->id])->id),
        new MessageAbout('patient_due', PatientDue::factory()->create(['person_id' => $otherPerson->id])->id),
        new MessageAbout('checkout', (string) Str::uuid7()),
    ];
    // The id of a payment under the name of another thing, and a thing that nobody pays.
    $this->things[] = new MessageAbout('patient_due', $this->things[0]->id);
    $this->things[] = new MessageAbout('booking', $this->things[0]->id);
});

it('answers for many things as it answers for each', function (): void {
    foreach ([$this->payer, $this->other] as $login) {
        $many = app(LoginThatPaid::class)->paidBy($login->id, $this->things);

        foreach ($this->things as $thing) {
            expect(in_array($thing->id, $many[$thing->type] ?? [], true))->toBe(app(LoginThatPaid::class)->mayStillHear($login->id, null, $thing));
        }
    }
    expect(app(LoginThatPaid::class)->paidBy($this->payer->id, $this->things))->toHaveCount(2)
        ->and(app(LoginThatPaid::class)->paidBy($this->payer->id, $this->things)['checkout'])->toHaveCount(3);
});

it('asks one statement for each kind of thing, and none for nothing', function (): void {
    $asked = function (array $things): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(LoginThatPaid::class)->paidBy($this->payer->id, $things);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($asked($this->things))->toBe(2)->and($asked([]))->toBe(0)->and($asked([new MessageAbout('booking', (string) Str::uuid7())]))->toBe(0);
});
