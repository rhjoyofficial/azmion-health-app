<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Speciality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AiServiceFake;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/* A switch that is off is off in the Action, not only on the page (plan-WP-21, Settings). */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
});

it('calls everything beyond normal while nothing is sorted', function (): void {
    HelperScene::sortsNothing();
    $this->scene->say(HelperScene::ASKED);

    expect($this->scene->kinds())->toBe(['question', 'beyond_normal'])->and($this->scene->job())->toBeNull()->and($this->scene->ai->calls)->toBe([]);
});

it('gives no information while that is off, neither to a question nor to a pressed topic', function (): void {
    AiServiceFake::setting('helper.general_info', false);
    $this->scene->say(HelperScene::ASKED);
    $this->scene->work();
    $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['topic' => 'dry_throat', 'clientKey' => (string) Str::uuid7()])->assertCreated();

    expect($this->scene->kinds())->toBe(['question', 'refused', 'question', 'refused'])->and($this->scene->lines()[1][2])->toBe('switch_off')->and($this->scene->lines()[3][2])->toBe('switch_off');
});

it('shows no topics and no medicines on the page while these are off', function (): void {
    expect($this->scene->page()->inertiaProps('topics'))->not->toBe([]);
    AiServiceFake::setting('helper.general_info', false);
    AiServiceFake::setting('helper.medicine_explainer', false);

    expect($this->scene->page()->inertiaProps('topics'))->toBe([])->and($this->scene->page()->inertiaProps('medicines'))->toBe([]);
});

it('names no kind of doctor while the finder is off, and does not even show the list to the AI', function (): void {
    AiServiceFake::setting('helper.doctor_finder', false);
    $this->scene->ai->results['patient_chat_answer'] = ['topic' => null, 'speciality' => Speciality::factory()->create(['is_active' => true])->slug];
    $this->scene->say(HelperScene::ASKED);
    $this->scene->work();
    $wish = $this->scene->wishes('patient_chat_answer')[0];

    expect($wish['inputs']['specialities'])->toBe([])->and($this->scene->lines()[1][2])->toBe('no_approved_text');
});

it('takes the switch as it is when the answer comes, not as it was when somebody asked', function (): void {
    $this->scene->say(HelperScene::ASKED);
    HelperScene::sortsNothing();
    $this->scene->work();

    expect($this->scene->kinds())->toBe(['question', 'beyond_normal'])->and(HelperScene::jobs())->toBe([['triage', 'switched_off', 'switch_off']]);
});
