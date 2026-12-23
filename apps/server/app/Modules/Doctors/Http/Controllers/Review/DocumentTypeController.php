<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Review;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Doctors\Actions\Review\SaveDocumentType;
use App\Modules\Doctors\Http\Requests\Review\SaveDocumentTypeRequest;
use App\Modules\Doctors\Http\Support\Review\ReviewAnswer;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The list of documents a doctor must send (plan-WP-11 decision 15). A type is never deleted: it is switched off. */
final class DocumentTypeController
{
    public function index(): Response
    {
        // The versions before the rows: a form never carries a newer version than the values it was filled with.
        $versions = [];
        foreach (DoctorDocumentType::query()->pluck('id') as $id) {
            $versions[(string) $id] = (string) ETag::of('doctor_document_types', (string) $id);
        }
        $types = DoctorDocumentType::query()->orderBy('sort')->orderBy('code')->get();

        return Inertia::render('admin/doctor-document-types/index', [
            'types' => array_values($types->map(fn (DoctorDocumentType $type): array => [
                'code' => $type->code,
                'name' => ReviewWords::name($type),
                'isRequired' => $type->is_required,
                'requiredWhen' => $type->required_when,
                'accepts' => $type->accepts,
                'hasNumber' => $type->has_number,
                'hasExpiry' => $type->has_expiry,
                'sort' => $type->sort,
                'isActive' => $type->is_active,
                'isLocked' => $type->code === DoctorDocumentType::BMDC_REGISTRATION,
                'version' => $versions[$type->id] ?? '',
                'save' => ReviewWords::write("/admin/doctor-document-types/{$type->id}"),
            ])->all()),
            'formats' => SaveDocumentType::FORMATS,
            'actions' => [
                'create' => ReviewWords::write('/admin/doctor-document-types'),
                'specialities' => PublicUrl::to('/admin/specialities'),
            ],
        ]);
    }

    public function store(SaveDocumentTypeRequest $request, SaveDocumentType $save): RedirectResponse
    {
        $save->create(ReviewAnswer::reader($request), self::fields($request), (string) $request->text('reason'));

        return ReviewAnswer::done('/admin/doctor-document-types', 'type_added');
    }

    public function update(SaveDocumentTypeRequest $request, string $type, SaveDocumentType $save): RedirectResponse
    {
        $save->update(ReviewAnswer::reader($request), $type, self::fields($request), (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done('/admin/doctor-document-types', 'type_saved');
    }

    /** @return array{name_bn: string, name_en: string, is_required: bool, required_when: string, accepts: list<string>, has_number: bool, has_expiry: bool, sort: int, is_active: bool} */
    private static function fields(SaveDocumentTypeRequest $request): array
    {
        /** @var list<string> $accepts */
        $accepts = array_values(array_intersect(SaveDocumentType::FORMATS, (array) $request->validated('accepts')));

        return [
            'name_bn' => (string) $request->text('name_bn'),
            'name_en' => (string) $request->text('name_en'),
            'is_required' => $request->boolean('is_required'),
            'required_when' => (string) $request->validated('required_when'),
            'accepts' => $accepts,
            'has_number' => $request->boolean('has_number'),
            'has_expiry' => $request->boolean('has_expiry'),
            'sort' => (int) $request->validated('sort'),
            'is_active' => $request->boolean('is_active'),
        ];
    }
}
