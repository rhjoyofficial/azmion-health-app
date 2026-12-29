<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Shares\ExtendShare;
use App\Modules\Vault\Actions\Shares\ListShares;
use App\Modules\Vault\Actions\Shares\PaperToShare;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use App\Modules\Vault\Actions\Shares\ShareGuard;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Actions\Shares\StopShare;
use App\Modules\Vault\Actions\Shares\StopSharesWithDoctor;
use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Contracts\ShareableDoctors;
use App\Modules\Vault\Http\Requests\DoctorSearchWord;
use App\Modules\Vault\Http\Requests\ExtendShareRequest;
use App\Modules\Vault\Http\Requests\ShareItemsRequest;
use App\Modules\Vault\Http\Resources\ShareResource;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Response;

/**
 * My shares: the list, share with a doctor, extend, stop (plan-WP-18 decisions 39 to 43). For the own side only: the route lets a
 * reader of the vault in, so every page asks ShareGuard, and every write asks it again in its Action.
 */
final class SharesController
{
    private const int DOCTORS_SHOWN = 20;

    /** Flash key: what the share that opens "My shares" has done. */
    private const string JUST_SHARED = 'vault.just_shared';

    public function __construct(private readonly ShareGuard $guard, private readonly Clock $clock) {}

    public function index(Request $request, ListShares $shares, SettingsService $settings): Response
    {
        $person = BindPerson::person($request);
        $this->guard->authorize(VaultPages::user($request), $person->id);
        ['live' => $live, 'ended' => $ended, 'titles' => $titles] = $shares->handle($person->id);
        VaultPages::logRead($request);
        $justShared = $request->session()->get(self::JUST_SHARED);

        return VaultPages::patient('shares', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'live' => ShareResource::liveRows($person->id, $live, $titles),
            'ended' => ShareResource::endedRows($ended, $titles),
            'shareWindow' => ShareEnd::offered($settings),
            'now' => $this->clock->now()->toIso8601String(),
            'newUrl' => self::url($person->id).'/new',
            'backUrl' => "/app/people/{$person->id}/vault",
            ...(is_array($justShared) ? ['justShared' => $justShared] : []),
        ]);
    }

    public function create(Request $request, SettingsService $settings): Response|RedirectResponse
    {
        $person = BindPerson::person($request);
        $this->guard->authorize(VaultPages::user($request), $person->id);
        $wanted = $request->query('item');
        $chosen = is_string($wanted) && Str::isUuid($wanted) ? PaperToShare::of($person->id)->whereKey(strtolower($wanted))->first() : null;
        if ($chosen === null && is_string($wanted) && Str::isUuid($wanted) && $this->isDeleted($person->id, strtolower($wanted))) {
            return redirect(VaultAddress::of($person->id), 303)->withErrors(['form' => Words::get('vault_errors.paper_gone')]);
        }
        $papers = ListQuery::from($request)->defaultSort('-occurred_on')->cursor(PaperToShare::of($person->id));
        VaultPages::logRead($request);

        return VaultPages::patient('share-new', [
            'personName' => $person->display_name,
            'barName' => VaultPages::barName($request),
            'chosen' => $chosen === null ? null : ShareResource::paper($chosen),
            'items' => $papers->through(ShareResource::paper(...)),
            'maxItems' => $settings->int('vault.share_max_items'),
            'shareWindow' => ShareEnd::offered($settings),
            'now' => $this->clock->now()->toIso8601String(),
            'searchUrl' => self::url($person->id).'/doctors',
            'shareUrl' => self::url($person->id),
            'backUrl' => self::url($person->id),
        ]);
    }

    public function doctors(Request $request, ShareableDoctors $doctors): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $this->guard->authorize(VaultPages::user($request), $personId);
        $found = $doctors->search(DoctorSearchWord::of($request), self::DOCTORS_SHOWN);

        return new JsonResponse(['data' => array_map(fn (ShareableDoctor $doctor): array => ShareResource::doctor($personId, $doctor), $found)], headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Until when the chosen doctor can read which papers already: a later end stays (decision 39), so the question before a share names
     * it. Ids and ends only; the form that asks has written its row in the access log.
     */
    public function reads(Request $request, ListShares $shares): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $this->guard->authorize(VaultPages::user($request), $personId);
        $reads = $shares->ofDoctor($personId, (string) $request->route('doctor'));

        return new JsonResponse(['data' => array_map(ShareResource::reads(...), $reads)], headers: ['Cache-Control' => 'no-store, private']);
    }

    public function store(ShareItemsRequest $request, ShareItemsWithDoctor $share): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $shared = $share->handle(VaultPages::user($request), $personId, $request->itemIds(), $request->doctorId(), $request->end());

        return redirect(self::url($personId), 303)->with(self::JUST_SHARED, ShareResource::justShared($shared));
    }

    public function extend(ExtendShareRequest $request, ExtendShare $extend): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $extend->handle(VaultPages::user($request), $personId, (string) $request->route('grant'), $request->end());

        return redirect(self::url($personId), 303);
    }

    public function destroy(Request $request, StopShare $stop): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $stop->handle(VaultPages::user($request), $personId, (string) $request->route('grant'));

        return redirect(self::url($personId), 303);
    }

    public function destroyDoctor(Request $request, StopSharesWithDoctor $stop): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $stop->handle(VaultPages::user($request), $personId, (string) $request->route('doctor'));

        return redirect(self::url($personId), 303);
    }

    /** Pressed on an old page of a paper that is deleted meanwhile: an empty form would say nothing about it. */
    private function isDeleted(string $personId, string $itemId): bool
    {
        return VaultItem::query()->where('person_id', $personId)->whereKey($itemId)->where('status', 'deleted')->exists();
    }

    private static function url(string $personId): string
    {
        return "/app/people/{$personId}/vault/shares";
    }
}
