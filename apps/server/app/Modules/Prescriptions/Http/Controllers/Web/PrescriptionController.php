<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Web;

use App\Core\Auth\Contracts\PickedPerson;
use App\Core\Documents\PdfNotMade;
use App\Core\Http\ListQuery;
use App\Core\Ui\UiPreferences;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Prescriptions\Actions\Paper\PaperToHand;
use App\Modules\Prescriptions\Actions\Patient\MarkOpened;
use App\Modules\Prescriptions\Http\Support\PatientPage;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Reads\ListPrescriptions;
use App\Modules\Prescriptions\Reads\ShowPrescription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The prescriptions in the patient area (plan-WP-17 decision 36): the list of one person, one paper, an older version, and the file. Who may
 * read is asked by `person:prescriptions` for the list and by ShowPrescription for a paper; what is hidden, a draft, a stranger's and an
 * unknown id are one 404.
 */
final readonly class PrescriptionController
{
    public function __construct(private PatientPage $page) {}

    /** The menu names no person: it sends on to the one picked on the home page, when this reader may read there, else to the own list. */
    public function menu(Request $request, PickedPerson $picked, PersonGuard $guard): RedirectResponse
    {
        $viewer = SignedInUser::of($request);
        $personId = $picked->for($request)['personId'] ?? null;
        if ($personId === null || $guard->basisOf($viewer, $personId, Scope::Prescriptions) === null) {
            $personId = Person::query()->where('user_id', $viewer->id)->value('id');
        }
        abort_if(! is_string($personId), 404);

        return redirect()->to(PatientPage::listUrl($personId));
    }

    public function index(Request $request, ListPrescriptions $list): Response
    {
        [$person, $basis] = [BindPerson::person($request), BindPerson::basis($request)];
        $rows = $list->handle(SignedInUser::of($request), $person->id, ListQuery::from($request)->defaultLimit(20));
        $this->page->logRead($basis, $person->id, $person);

        return AuthPages::render('patient/prescriptions/index', [
            'person' => ['name' => $person->display_name],
            'barName' => PatientPage::barName($basis, $person),
            'prescriptions' => $rows->through(static fn (array $row): array => [...$row, 'url' => PatientPage::url($row['id'])]),
        ]);
    }

    public function show(Request $request, ShowPrescription $show, MarkOpened $opened, string $prescription, ?string $version = null): Response
    {
        $shown = $show->handle(SignedInUser::of($request), $prescription, $version === null ? null : (int) $version);
        $this->page->logRead($shown->basis, $shown->prescription->person_id, $shown->prescription);
        $opened->handle(SignedInUser::of($request), $shown);

        return AuthPages::render('patient/prescriptions/show', $this->page->of(
            $shown, SignedInUser::of($request), Person::query()->findOrFail($shown->prescription->person_id), UiPreferences::for($request)->locale()));
    }

    /** The whole file before the first byte leaves, so nobody ever gets half a paper. Which file it is says PaperToHand. */
    public function pdf(Request $request, ShowPrescription $show, PaperToHand $paper, string $prescription, string $version): PlainResponse
    {
        $shown = $show->handle(SignedInUser::of($request), $prescription, (int) $version);
        abort_if($shown->basis === PersonBasis::Shared, 404);
        try {
            $pdf = $paper->handle($shown->prescription, $shown->version);
        } catch (PdfNotMade $e) {
            throw new ServiceUnavailableHttpException(60, 'The paper cannot be printed at this moment.', $e);
        }
        abort_if($pdf === null, 404);
        $this->page->logRead($shown->basis, $shown->prescription->person_id, $shown->prescription);

        return new PlainResponse($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename={$shown->prescription->number}-v{$shown->version->version_no}.pdf",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}
