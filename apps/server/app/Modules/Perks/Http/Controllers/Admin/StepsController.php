<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Controllers\Admin;

use App\Modules\Perks\Actions\ListSteps;
use App\Modules\Perks\Actions\SaveStep;
use App\Modules\Perks\Http\Requests\PerkNoteRequest;
use App\Modules\Perks\Http\Requests\SaveStepRequest;
use App\Modules\Perks\Http\Support\PerkOffice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The loyalty steps and the tiers of the shop (plan-WP-14 decision 9). Each press is one request to SaveStep. */
final class StepsController
{
    public function __construct(private readonly SaveStep $save) {}

    public function index(Request $request, ListSteps $list): Response
    {
        return Inertia::render('admin/perks/steps', $list->handle(PerkOffice::staff($request)));
    }

    /** @param 'loyalty'|'shop' $kind */
    public function store(SaveStepRequest $request, string $kind): RedirectResponse
    {
        $this->save->make(PerkOffice::staff($request), $kind, $request->terms());

        return PerkOffice::back('step_made', PerkOffice::STEPS);
    }

    /** @param 'loyalty'|'shop' $kind */
    public function on(PerkNoteRequest $request, string $kind, string $step): RedirectResponse
    {
        return $this->changed($this->save->change(PerkOffice::staff($request), $kind, strtolower($step), $request->note()));
    }

    /** @param 'loyalty'|'shop' $kind */
    public function terms(PerkNoteRequest $request, string $kind, string $step): RedirectResponse
    {
        // The terms of a loyalty step never change: people stand on it.
        abort_unless($kind === 'shop', 404);

        return $this->changed($this->save->change(PerkOffice::staff($request), $kind, strtolower($step), $request->note(),
            ['discount_bp' => $request->integer('discount_bp'), 'max_discount_taka' => $request->filled('max_discount_taka') ? $request->integer('max_discount_taka') : null]));
    }

    /** @param 'loyalty'|'shop' $kind */
    public function off(PerkNoteRequest $request, string $kind, string $step): RedirectResponse
    {
        $this->save->switchOff(PerkOffice::staff($request), $kind, strtolower($step), $request->note());

        return PerkOffice::back('step_off', PerkOffice::STEPS);
    }

    /** @param 'loyalty'|'shop' $kind */
    public function names(SaveStepRequest $request, string $kind, string $step): RedirectResponse
    {
        $this->save->rename(PerkOffice::staff($request), $kind, strtolower($step), $request->names());

        return PerkOffice::back('step_names', PerkOffice::STEPS);
    }

    private function changed(bool $isDone): RedirectResponse
    {
        return PerkOffice::back($isDone ? 'step_changed' : 'waits', PerkOffice::STEPS);
    }
}
