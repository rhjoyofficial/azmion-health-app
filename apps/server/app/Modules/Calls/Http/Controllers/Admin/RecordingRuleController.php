<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Calls\Actions\Rules\SetRecordingRule;
use App\Modules\Calls\Models\RecordingModeRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

/** How calls are recorded, by speciality, by kind of consult or both (CR-10, plan-WP-16 decision 37). Medical lead and admin. */
final class RecordingRuleController
{
    private const string LIST = '/admin/recording-rules';

    private const array KINDS = ['scheduled', 'instant', 'follow_up', 'referral', 'report_followup', 'alert_followup'];

    public function index(Request $request, AuditActorLabels $labels, SettingsService $settings): Response
    {
        $page = ListQuery::from($request)->defaultSort('-is_active')->pages(RecordingModeRule::query());
        $names = DB::table('specialities')->orderBy('sort_order')->orderBy('id')->get(['id', 'name_bn', 'name_en', 'is_active']);
        $byId = $names->keyBy('id');
        $people = array_values(array_unique(array_map(static fn (RecordingModeRule $rule): string => $rule->set_by, $page->data)));
        $staff = array_combine($people, $labels->labels(array_map(static fn (string $id): array => ['user_id' => $id, 'role' => null], $people)));
        /** @var callable(?stdClass): (array{bn: string, en: string}|null) $name */
        $name = static fn (?stdClass $row): ?array => $row === null ? null : ['bn' => $row->name_bn, 'en' => $row->name_en];

        return Inertia::render('admin/recording-rules', [
            'rules' => $page->through(static fn (RecordingModeRule $rule): array => [
                'ruleId' => $rule->id,
                'speciality' => $rule->speciality_id === null ? null : $name($byId->get($rule->speciality_id)),
                'kind' => $rule->booking_kind,
                'mode' => $rule->mode,
                'reason' => $rule->reason,
                'setByName' => $staff[$rule->set_by],
                'setAt' => $rule->created_at->toIso8601String(),
                'isActive' => $rule->is_active,
                'endUrl' => $rule->is_active ? PublicUrl::to(self::LIST.'/'.$rule->id) : null,
            ])->toArray(),
            'default' => $settings->enum('recordings.default_mode'),
            'specialities' => $names->where('is_active', true)->map(static fn (stdClass $row): array => ['id' => $row->id, 'name' => $name($row)])->values()->all(),
            'kinds' => self::KINDS,
            'actions' => ['set' => PublicUrl::to(self::LIST)],
        ]);
    }

    public function store(Request $request, SetRecordingRule $rules): RedirectResponse
    {
        $asked = $request->validate([
            'speciality_id' => ['bail', 'nullable', 'required_without:kind', 'uuid', Rule::exists('specialities', 'id')->where('is_active', true)],
            'kind' => ['bail', 'nullable', 'string', Rule::in(self::KINDS)],
            'mode' => ['bail', 'required', 'string', Rule::in(['off', 'audio_only', 'audio_video'])],
            'reason' => ['bail', 'required', 'string', 'min:10', 'max:500'],
        ]);
        /** @var 'off'|'audio_only'|'audio_video' $mode */
        $mode = $asked['mode'];
        $rules->set(self::actor($request), $asked['speciality_id'] ?? null, $asked['kind'] ?? null, $mode, trim($asked['reason']));

        return self::saved('recording_office.rules.saved');
    }

    public function destroy(Request $request, string $rule, SetRecordingRule $rules): RedirectResponse
    {
        $asked = $request->validate(['reason' => ['bail', 'required', 'string', 'min:10', 'max:500']]);
        $rules->end(self::actor($request), $rule, trim($asked['reason']));

        return self::saved('recording_office.rules.ended');
    }

    private static function saved(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(PublicUrl::to(self::LIST), 303);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
