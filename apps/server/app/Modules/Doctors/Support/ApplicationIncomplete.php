<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * 422 `application_incomplete`: an application that was sent too early, with one line for every part that is missing
 * (plan-WP-11 decision 20): `specialities`, and `documents.<code>` for each document.
 */
final class ApplicationIncomplete extends RuntimeException implements ShouldntReport
{
    /** @param  Collection<int, DoctorDocumentType>  $documents */
    public function __construct(
        private readonly bool $hasSpeciality,
        private readonly Collection $documents,
    ) {
        parent::__construct('application_incomplete');
    }

    /** @return array<string, string> field => words */
    public function errors(): array
    {
        $errors = $this->hasSpeciality ? [] : ['specialities' => Words::get('doctors.problem.speciality_missing')];
        $name = app()->getLocale() === 'en' ? 'name_en' : 'name_bn';
        foreach ($this->documents as $type) {
            $errors["documents.{$type->code}"] = Words::get('doctors.problem.document_missing', ['name' => (string) $type->getAttribute($name)]);
        }

        return $errors;
    }

    public function render(Request $request): Response
    {
        $errors = $this->errors();
        if ($request->hasHeader('X-Inertia')) {
            return redirect()->back(303)->withErrors($errors);
        }

        return ProblemDetails::response($request, 422, 'application_incomplete', Words::get('doctors.problem.application_incomplete'),
            extensions: ['errors' => array_map(fn (string $words): array => [$words], $errors)]);
    }
}
