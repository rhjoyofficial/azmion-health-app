<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Templates;

use App\Models\User;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\DoctorPortal\Support\OwnShelf;
use App\Modules\DoctorPortal\Support\WorkProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Keeps what a doctor writes often (plan-WP-19 decision 10): medicines with their doses, advice, tests, a note. Never the patient and never
 * the diagnosis: TemplateRequest has no field for them. A name that is taken is replaced only when the doctor says so.
 */
final class SaveTemplate
{
    /**
     * @param  array<string, mixed>  $body  checked by TemplateRequest
     * @return string the id
     *
     * @throws WorkProblem name_taken, shelf_full
     */
    public function handle(User $user, string $kind, string $name, array $body, bool $replaces): string
    {
        $doctorId = OwnShelf::doctor($user);

        return DB::transaction(function () use ($doctorId, $kind, $name, $body, $replaces): string {
            OwnShelf::lock($doctorId);
            $same = DoctorTemplate::query()->where('doctor_id', $doctorId)->where('kind', $kind)->where('name', $name)->first();
            if ($same !== null) {
                if (! $replaces) {
                    throw new WorkProblem('name_taken', 422, 'name');
                }
                $same->update(['body' => $body]);

                return $same->id;
            }
            if (DoctorTemplate::query()->where('doctor_id', $doctorId)->count() >= OwnShelf::TEMPLATES) {
                throw new WorkProblem('shelf_full', 422, 'name');
            }

            return DoctorTemplate::query()->create(['doctor_id' => $doctorId, 'kind' => $kind, 'name' => $name, 'body' => $body])->id;
        });
    }

    /** @throws WorkProblem name_taken */
    public function rename(User $user, string $templateId, string $name): void
    {
        $doctorId = OwnShelf::doctor($user);
        DB::transaction(function () use ($doctorId, $templateId, $name): void {
            OwnShelf::lock($doctorId);
            $template = DoctorTemplate::query()->where('doctor_id', $doctorId)->whereKey($templateId)->first() ?? throw new NotFoundHttpException;
            if (DoctorTemplate::query()->where('doctor_id', $doctorId)->where('kind', $template->kind)->where('name', $name)->whereKeyNot($templateId)->exists()) {
                throw new WorkProblem('name_taken', 422, 'name');
            }
            $template->update(['name' => $name]);
        });
    }

    /** One that is gone already is gone: a second press is no error. */
    public function delete(User $user, string $templateId): void
    {
        DoctorTemplate::query()->where('doctor_id', OwnShelf::doctor($user))->whereKey($templateId)->delete();
    }
}
