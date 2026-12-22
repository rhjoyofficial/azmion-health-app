<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\DraftConsentText;
use App\Modules\Accounts\Actions\Consent\PublishConsentText;
use App\Modules\Accounts\Actions\Consent\UpdateConsentDraft;
use App\Modules\Accounts\Http\Requests\ConsentTextRequest;
use App\Modules\Accounts\Http\Requests\PublishConsentTextRequest;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentTexts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-36, the consent texts (plan-WP-08 decision 25; props: types/admin-pages.d.ts ConsentTextsPageProps and
 * ConsentTextEditPageProps). Who: `accounts.consent_texts.publish` (ADM) on every route; publishing also takes a fresh
 * step-up, asked by the route and again by its Action. The texts are company wording, not patient data. Every write
 * carries a reason, answers 303 and shows a toast; a save also carries the row version of its language, a publish the one
 * of both drafts, as the page showed them, and an old one is refused (StaleWrite, 409).
 */
final class ConsentTextController
{
    private const string BASE = '/admin/consent-texts';

    public function index(): Response
    {
        // The keys are a small fixed set, so one list; the words themselves are not read here.
        $documents = ConsentDocument::query()->orderBy('key')->orderByDesc('version')->orderBy('locale')
            ->get(['id', 'key', 'audience', 'signup_tick', 'is_required', 'purposes', 'version', 'status', 'published_at']);

        return Inertia::render('admin/consent-texts/index', [
            'keys' => $documents->groupBy('key')->map(fn (Collection $rows, string $key): array => self::row($key, $rows))->values()->all(),
            'actions' => ['create' => PublicUrl::to(self::BASE)],
        ]);
    }

    public function store(ConsentTextRequest $request, DraftConsentText $draft): RedirectResponse
    {
        $key = (string) $request->validated('key');
        $version = $draft->handle($key, $request->purposes(), $request->text('title'), $request->text('body'), $request->text('reason'));

        return self::done('accounts.admin.toast.consent_text_drafted', self::url($key, $version));
    }

    public function show(string $key, string $version): Response
    {
        // The row versions first, the words after them: a save in between makes a version old, never the words.
        $rowVersions = ConsentTexts::rowVersions(self::version($key, (int) $version));
        $texts = self::version($key, (int) $version);
        $any = $texts->first() ?? abort(404);
        $isDraft = $any->status === 'draft';
        $earlier = ConsentDocument::query()->where('key', $key)->where('version', '<', $any->version)->orderByDesc('version')->first();

        return Inertia::render('admin/consent-texts/edit', [
            'textKey' => $key,
            'version' => $any->version,
            'draftVersion' => $isDraft ? ConsentTexts::draftVersion($rowVersions) : null,
            'status' => $any->status,
            'audience' => $any->audience,
            'signupTick' => $any->signup_tick,
            'required' => $any->is_required,
            'purposes' => $any->purposes,
            'lockedPurposes' => $earlier->purposes ?? [],
            'texts' => [
                'bn' => self::language($texts->firstWhere('locale', 'bn') ?? abort(404), $isDraft, $rowVersions),
                'en' => self::language($texts->firstWhere('locale', 'en') ?? abort(404), $isDraft, $rowVersions),
            ],
            'actions' => [
                'publish' => $isDraft && ConsentTexts::complete($texts) ? self::url($key, $any->version).'/publish' : null,
                'back' => PublicUrl::to(self::BASE),
            ],
        ]);
    }

    public function update(ConsentTextRequest $request, UpdateConsentDraft $update, string $doc): RedirectResponse
    {
        $document = ConsentDocument::query()->findOrFail(strtolower($doc));
        $update->handle($document->id, $request->purposes(), $request->text('title'), $request->text('body'), $request->text('reason'), ETag::sent($request));

        return self::done('accounts.admin.toast.consent_text_saved', self::url((string) $document->key, $document->version));
    }

    public function publish(PublishConsentTextRequest $request, PublishConsentText $publish, string $key, string $version): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $publish->handle($user, $key, (int) $version, ETag::sent($request), $request->reason());

        return self::done('accounts.admin.toast.consent_text_published', self::url($key, (int) $version));
    }

    /**
     * @param  Collection<int, ConsentDocument>  $rows  newest version first, one row a language
     * @return array<string, mixed> ConsentTextKeyRow
     */
    private static function row(string $key, Collection $rows): array
    {
        $latest = $rows->firstOrFail();

        return [
            'key' => $key,
            'audience' => $latest->audience,
            'signupTick' => $latest->signup_tick,
            'required' => $latest->is_required,
            'purposes' => $latest->purposes,
            'versions' => $rows->unique('version')->map(fn (ConsentDocument $row): array => [
                'version' => $row->version,
                'status' => $row->status,
                'publishedAt' => $row->published_at === null ? null : DhakaTime::toDhaka($row->published_at)->toIso8601String(),
                'url' => self::url($key, $row->version),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, string>  $rowVersions  by document id
     * @return array{documentId: string, version: string, title: string, body: string, updateUrl: string|null} ConsentTextLanguage
     */
    private static function language(ConsentDocument $text, bool $isDraft, array $rowVersions): array
    {
        return [
            'documentId' => $text->id,
            'version' => $rowVersions[$text->id] ?? abort(404),
            'title' => (string) $text->title,
            'body' => (string) $text->body,
            'updateUrl' => $isDraft ? PublicUrl::to(self::BASE.'/'.$text->id) : null,
        ];
    }

    /** @return Collection<int, ConsentDocument> the rows of one version of a key, one a language */
    private static function version(string $key, int $version): Collection
    {
        return ConsentDocument::query()->where('key', $key)->where('version', $version)->orderBy('locale')->get()->toBase();
    }

    private static function url(string $key, int $version): string
    {
        return PublicUrl::to(self::BASE."/{$key}/{$version}");
    }

    private static function done(string $toast, string $url): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse($url, 303);
    }
}
