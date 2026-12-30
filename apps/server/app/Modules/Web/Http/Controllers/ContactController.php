<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Support\Actions\Contact\WriteContactMessage;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Web\Http\Requests\ContactRequest;
use App\Modules\Web\Support\ContactForm;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** GET and POST /{locale}/contact (site.contact; WB-13, plan-WP-15 decision 32): who we are, and a message to us without a login. */
final class ContactController
{
    public function __construct(private readonly ContactForm $form, private readonly ReadPublicVideos $videos) {}

    public function show(Request $request, string $locale, SettingsService $settings, SiteProps $props): Response
    {
        $topic = $request->query('topic');
        $asked = $request->query('video');
        $video = is_string($asked) ? $this->videos->find(strtolower($asked), $locale) : null;
        $issuer = $settings->json('documents.issuer');

        return Inertia::render('website/contact', [
            ...$props->page($request, new Seo(
                title: Words::get('site.contact.title'),
                description: Words::get('site.contact.lead'),
                canonical: SiteUrl::path('site.contact', $locale),
                alternates: SiteAlternates::of('site.contact'),
                mayBeIndexed: $request->query->count() === 0,
            )),
            'token' => $this->form->token(),
            'topics' => WriteContactMessage::TOPICS,
            // From the page of the video the topic is chosen already.
            'topic' => $video !== null ? 'shown_in_video' : (is_string($topic) && in_array($topic, WriteContactMessage::TOPICS, true) ? $topic : null),
            'video' => $video === null ? null : ['id' => $video['id'], 'title' => $video['title']],
            'company' => array_map(fn (string $key): ?string => is_string($issuer[$key] ?? null) && trim($issuer[$key]) !== '' ? trim($issuer[$key]) : null, ['name' => 'name', 'address' => 'address', 'email' => 'email']),
            'phone' => PhoneFormat::real($settings->string('brand.support_phone')),
            'sendUrl' => SiteUrl::path('site.contact.store', $locale),
            'emergencyUrl' => SiteUrl::path('site.emergency', $locale),
            // About an own consult it is better with the login: then we know which one it is.
            'complaintsUrl' => SiteUrl::other('app.complaints.index'),
        ]);
    }

    /** The same answer for everybody: a number. Nothing is sent to the phone or the address that was typed. */
    public function store(ContactRequest $request, string $locale, WriteContactMessage $write): JsonResponse
    {
        try {
            $video = $request->video();
            $message = $write->handle(
                $this->form->id($request->text('token'), $request->text('website')), $request->text('topic'), $request->text('name'), $request->phone(), $request->email(),
                $request->text('body'), $video === null || $this->videos->find($video, $locale) === null ? null : $video, $locale,
            );
        } catch (SupportProblem $problem) {
            $answer = $problem->render($request);

            // With a fresh token the same words can go again.
            return $answer instanceof JsonResponse ? $answer->setData([...(array) $answer->getData(true), 'token' => $this->form->token()]) : throw $problem;
        }

        return new JsonResponse(['number' => $message->number, 'isDanger' => $message->urgent_at !== null, 'token' => $this->form->token()], 201);
    }
}
