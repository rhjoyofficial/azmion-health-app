<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Modules\Perks\Actions\ListEarnRules;
use App\Modules\Perks\Actions\SaveEarnRule;
use App\Modules\Perks\Actions\ShowPerkNumbers;
use App\Modules\Perks\Http\Requests\EarnRuleRequest;
use App\Modules\Perks\Http\Requests\PerkNoteRequest;
use App\Modules\Perks\Http\Support\PerkOffice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The rules for earning tokens, and all tokens and invites in numbers (WP-14c). */
final class EarnRulesController
{
    public function index(Request $request, ListEarnRules $list): Response
    {
        return Inertia::render('admin/perks/earn-rules', $list->handle(PerkOffice::staff($request), $request));
    }

    public function numbers(ShowPerkNumbers $numbers): Response
    {
        return Inertia::render('admin/perks/tokens', $numbers->handle());
    }

    public function store(EarnRuleRequest $request, SaveEarnRule $save): RedirectResponse
    {
        $save->make(PerkOffice::staff($request), $request->terms());

        return PerkOffice::back('rule_made', PerkOffice::RULES);
    }

    public function on(PerkNoteRequest $request, string $rule, SaveEarnRule $save): RedirectResponse
    {
        $save->askOn(PerkOffice::staff($request), strtolower($rule), $request->note(), ETag::sent($request));

        return PerkOffice::back('waits', PerkOffice::RULES);
    }

    public function off(PerkNoteRequest $request, string $rule, SaveEarnRule $save): RedirectResponse
    {
        $save->switchOff(PerkOffice::staff($request), strtolower($rule), $request->note(), ETag::sent($request));

        return PerkOffice::back('rule_off', PerkOffice::RULES);
    }
}
