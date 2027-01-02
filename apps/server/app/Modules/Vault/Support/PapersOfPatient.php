<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Policies\VaultItemPolicy;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The papers of a patient for the doctor of a consult (plan-WP-19 decision 7), as plain values: only the Vault module uses its own models.
 * What the person hides is left out in the query and nothing says so. The page of a prescription is not here: the list of the signed
 * prescriptions has it. Whoever asks has asked for the consult; the policy asks once more for each paper that is opened.
 */
final readonly class PapersOfPatient
{
    public function __construct(private VaultItemPolicy $policy, private ItemPages $pages, private AccessLogger $access, private SettingsService $settings) {}

    /** @return Paginated<array{id: string, kind: string, title: string, on: string}> the newest first */
    public function page(User $doctor, string $personId, ListQuery $list): Paginated
    {
        /** @var Builder<VaultItem> $papers */
        $papers = VaultItem::query()->where('vault_items.status', 'active')->whereNull('vault_items.prescription_version_id')->withoutHiddenFor($doctor, $personId);

        return $list->defaultSort('-occurred_on')->cursor($papers)
            ->through(static fn (VaultItem $paper): array => ['id' => $paper->id, 'kind' => $paper->kind, 'title' => $paper->title, 'on' => $paper->occurred_on->format('Y-m-d')]);
    }

    /**
     * One paper with short-lived links to its pages, and its line in the access log. The links ask the policy again at every fetch.
     *
     * @param  string|null  $emergencyAccessId  the emergency that opens it; null: a consult
     * @return array<string, mixed>
     */
    public function open(User $doctor, string $personId, string $itemId, ?string $emergencyAccessId = null): array
    {
        $paper = VaultItem::query()->whereKey($itemId)->where('person_id', $personId)->whereNull('prescription_version_id')->first();
        if ($paper === null || ! $this->policy->viewAsDoctor($doctor, $paper)->allowed()) {
            throw new NotFoundHttpException;
        }
        $this->access->log($personId, $paper, $emergencyAccessId === null ? AccessBasis::Consult : AccessBasis::Emergency, $emergencyAccessId);

        return ['kind' => $paper->kind, 'title' => $paper->title, 'on' => $paper->occurred_on->format('Y-m-d'),
            'pages' => $this->pages->links($paper, 'console.vault.files.show'), 'linkMinutes' => $this->settings->int('files.url_minutes')];
    }
}
