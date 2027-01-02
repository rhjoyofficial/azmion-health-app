<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Vault\Actions\Alerts\EscalateAlert;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\EscalationReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The notices of a dangerous value in the notice centre (plan-WP-18 decisions 31, 35 and 36, plan-WP-15 decision 16): whole for whoever
 * may open the alert today. They had a title and nothing else: no "no doctor has answered yet", and no way to the alert.
 */

beforeEach(function (): void {
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
});

it('leads the patient\'s side to the alert that no doctor has answered', function (string $key): void {
    $son = BookingFixtures::caregiver($this->person, ['vault_all', 'consult_on_behalf']);
    [$stranger] = PeopleFixtures::patient('Salma Khatun');
    DB::transaction(fn () => app(EscalateAlert::class)->handle($this->alert, $this->alert->observation()->firstOrFail(), EscalationReason::cases()[0]));
    DB::table('notifications')->delete();
    foreach ([$this->user, $son, $stranger] as $reader) {
        NoticeFixtures::row($reader, $key, ['type' => 'critical_alert', 'id' => $this->alert->id, 'person' => $this->person->id]);
    }
    $whole = ['body' => "Text of {$key}", 'href' => "/app/people/{$this->person->id}/vault/alerts/{$this->alert->id}"];

    expect(NoticeFixtures::shown($this->user, $key))->toMatchArray($whole)
        ->and(NoticeFixtures::inApp($this->user, $key)['body'])->toBe("Text of {$key}")
        ->and(NoticeFixtures::shown($son, $key))->toMatchArray($whole)
        ->and(NoticeFixtures::shown($stranger, $key))->toMatchArray(['body' => null, 'href' => null]);

    app(EndCaregiverLink::class)->handle($this->user, (string) DB::table('caregiver_links')->where('caregiver_user_id', $son->id)->value('id'));
    expect(NoticeFixtures::shown($son, $key))->toMatchArray(['body' => null, 'href' => null]);
})->with([AlertNotices::ESCALATED, AlertNotices::ANSWERED]);

it('leads a doctor on duty to the alert that waits, and nobody whose shift is over', function (): void {
    $key = AlertNotices::WAITING;
    DB::table('notifications')->delete();
    NoticeFixtures::row($this->doctor, $key, ['type' => 'critical_alert', 'id' => $this->alert->id]);

    expect(NoticeFixtures::shown($this->doctor, $key))->toMatchArray(['body' => "Text of {$key}", 'href' => "/console/critical-alerts/{$this->alert->id}"]);

    AlertFixtures::endShift($this->shift);
    expect(NoticeFixtures::shown($this->doctor, $key))->toMatchArray(['title' => "Title of {$key}", 'body' => null, 'href' => null]);
});
