<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Support\Models\ComplaintStatement;
use App\Modules\Support\Support\ComplaintNews;
use Illuminate\Testing\TestResponse;
use Tests\Support\ComplaintFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SupportFixtures;

/*
 * The doctor's side (plan-WP-15 decision 29, T12): a question of ours, one answer, and nothing that says who complained.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    [$this->booking, $this->doctor] = ComplaintFixtures::visit($this->patient);
    $this->case = ComplaintFixtures::taken($this->admin, ComplaintFixtures::filed($this->patient, 'doctor_conduct', visit: $this->booking->id));
});

function wp15bAskDoctor(bool $namesVisit = false, ?User $by = null): TestResponse
{
    $answer = SupportFixtures::post($by ?? test()->admin, '/admin/complaints/'.test()->case->id.'/ask-doctor', ['question' => 'How do you begin a visit?', 'names_visit' => $namesVisit]);
    ComplaintFixtures::settle();

    return $answer;
}

it('shows the doctor the question, the date and nothing else', function (): void {
    wp15bAskDoctor()->assertSessionHasNoErrors();
    $question = ComplaintStatement::query()->sole();
    expect(ComplaintFixtures::told(ComplaintNews::QUESTION))->toBe([$this->doctor->id])
        ->and($question->answer_by->toIso8601ZuluString())->toBe('2027-01-18T17:59:59Z');

    $pages = ['/console/questions', "/console/questions/{$question->id}", '/console/bookings', "/console/bookings/{$this->booking->id}", '/console/complaints', '/console'];
    foreach ($pages as $page) {
        expect(json_encode(SupportFixtures::page($this->doctor, $page)))->not->toContain($this->case->number)->not->toContain($this->case->id)->not->toContain('laughed');
    }
    expect(SupportFixtures::page($this->doctor, "/console/questions/{$question->id}")['question'])->toMatchArray(['question' => 'How do you begin a visit?', 'visitAt' => null]);
    SupportFixtures::get(FlowsFixtures::login(['DOC']), "/console/questions/{$question->id}")->assertNotFound();
});

it('takes one answer, and tells whoever handles the case', function (): void {
    wp15bAskDoctor();
    wp15bAskDoctor()->assertSessionHasErrors('question');
    $url = '/console/questions/'.ComplaintStatement::query()->sole()->id.'/answer';
    SupportFixtures::post($this->doctor, $url, ['answer' => 'With a greeting'])->assertSessionHasNoErrors();
    SupportFixtures::post($this->doctor, $url, ['answer' => 'Something else'])->assertSessionHasErrors('answer');

    expect(ComplaintFixtures::told(ComplaintNews::NEWS))->toBe([$this->admin->id])
        ->and(SupportFixtures::page($this->admin, "/admin/complaints/{$this->case->id}")['complaint']['questions'][0]['answer'])->toBe('With a greeting')
        ->and(json_encode(SupportFixtures::page($this->patient, "/app/complaints/{$this->case->id}")))->not->toContain('greeting');
});

it('names the visit only when the medical lead or an admin says so', function (): void {
    $office = SupportFixtures::staff();
    $other = ComplaintFixtures::taken($office, ComplaintFixtures::filed($this->patient, 'no_show', visit: $this->booking->id));
    SupportFixtures::post($office, "/admin/complaints/{$other->id}/ask-doctor", ['question' => 'Were you there?', 'names_visit' => true])->assertSessionHasErrors('names_visit');

    wp15bAskDoctor(true)->assertSessionHasNoErrors();
    expect(SupportFixtures::page($this->doctor, '/console/questions/'.ComplaintStatement::query()->sole()->id)['question']['visitAt'])->toBe($this->booking->scheduled_start->toIso8601ZuluString());
});

it('asks the handler to confirm an answer before the doctor was heard', function (): void {
    $resolve = fn (array $data = []) => SupportFixtures::post($this->admin, "/admin/complaints/{$this->case->id}/resolve", ['body' => 'We have decided.', ...$data]);
    $resolve()->assertSessionHasErrors('without_doctor');
    wp15bAskDoctor();
    $resolve()->assertSessionHasErrors('without_doctor');
    $this->clock->advance('4 days');
    $resolve()->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    expect($this->case->refresh()->status)->toBe('resolved');
    SupportFixtures::post($this->doctor, '/console/questions/'.ComplaintStatement::query()->sole()->id.'/answer', ['answer' => 'Late'])->assertSessionHasErrors('answer');
});
