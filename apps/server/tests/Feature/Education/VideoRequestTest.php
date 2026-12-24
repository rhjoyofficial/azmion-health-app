<?php

declare(strict_types=1);

use App\Modules\Education\Http\Requests\VideoRequest;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * A refused form of the health videos (plan-WP-23 "Threat model"): the words go back, what was typed does not go into the session.
 * A title can name an illness, a note can name a person.
 */

/** A form with two fields, sent through the web group as a page does it. */
function videoRequestForm(): VideoRequest
{
    return new class extends VideoRequest
    {
        public function rules(): array
        {
            return ['title' => ['required', 'max:5'], 'note' => ['required']];
        }
    };
}

beforeEach(function (): void {
    Route::middleware('web')->post('/test/video-form', function (Request $request): void {
        $form = videoRequestForm()::createFrom($request, videoRequestForm());
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->validateResolved();
    });
    Route::middleware('web')->post('/test/video-refusal', fn () => throw VideoProblem::of('topic_off', 'topic_id'));
});

const VIDEO_REQUEST_TYPED = ['title' => 'Living with HIV', 'description' => 'What Karim did', 'note' => '', 'topic_id' => 'x'];

it('sends an Inertia form back with the messages and without what was typed', function (string $address, array $fields): void {
    $this->from('/console/videos')->withHeaders(['X-Inertia' => 'true'])->post($address, VIDEO_REQUEST_TYPED)
        ->assertStatus(303)->assertRedirect('/console/videos')->assertSessionHasErrors($fields);

    expect(session()->has('_old_input'))->toBeFalse()
        ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('HIV')->not->toContain('Karim');
})->with([
    'a form' => ['/test/video-form', ['title', 'note']],
    'a refusal of an Action' => ['/test/video-refusal', ['topic_id']],
]);

it('answers a JSON caller with the fields, and repeats nothing that was typed', function (): void {
    $answer = $this->postJson('/test/video-form', VIDEO_REQUEST_TYPED)->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(array_keys($answer->json('errors')))->toBe(['title', 'note'])
        ->and((string) $answer->getContent())->not->toContain('HIV');
});
