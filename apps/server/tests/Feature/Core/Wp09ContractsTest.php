<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Http\Paginated;
use App\Core\Ids\SystemActor;
use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\RuleSets\Contracts\RuleEntries;
use App\Core\RuleSets\Defaults\NoNamedClinicians;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\Contracts\ScopeTargets;
use App\Core\Settings\ScopeTargetDirectory;
use App\Core\Settings\ScopeType;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * The Core contracts WP-09 adds and their fail-closed defaults (plan-WP-09 step 1; decisions 6, 14, 15, 19). The real
 * readers and handlers come with wave 1 and 2: these cases hold what Core answers with none of them registered, and
 * that a registered one is reached.
 */

/** A scope-target reader over a fixed list, for $types. */
function wp09ContractsReader(array $types, array $targets, string $prefix = ''): ScopeTargets
{
    return new class($types, $targets, $prefix) implements ScopeTargets
    {
        /** @var list<array{type: ScopeType, limit: int}> */
        public array $calls = [];

        /** @param list<ScopeType> $types @param array<string, string> $targets id => label */
        public function __construct(private readonly array $types, private readonly array $targets, private readonly string $prefix) {}

        public function scopeTypes(): array
        {
            return $this->types;
        }

        public function search(ScopeType $type, string $term, int $limit): array
        {
            $this->calls[] = ['type' => $type, 'limit' => $limit];
            $found = [];
            foreach ($this->targets as $id => $label) {
                if ($term === '' || str_contains(strtolower($label), strtolower($term))) {
                    $found[] = ['id' => $id, 'label' => $this->prefix.$label];
                }
            }

            return $found;
        }

        public function labels(ScopeType $type, array $ids): array
        {
            // A careless reader answers more than it was asked; the directory keeps only the asked ids.
            return array_map(fn (string $label): string => $this->prefix.$label, $this->targets);
        }
    };
}

/** An entry handler of $kind that holds nothing. */
function wp09ContractsHandler(RuleSetKind $kind): RuleEntries
{
    return new class($kind) implements RuleEntries
    {
        public function __construct(private readonly RuleSetKind $kind) {}

        public function kind(): RuleSetKind
        {
            return $this->kind;
        }

        public function columns(): array
        {
            return ['name'];
        }

        public function rules(): array
        {
            return ['name' => ['required', 'string']];
        }

        public function columnTypes(): array
        {
            return ['name' => ['type' => 'text', 'allowed' => null]];
        }

        public function prepare(array $input): array
        {
            return $input;
        }

        public function ordered(): bool
        {
            return false;
        }

        public function rows(RuleSet $set): array
        {
            return [];
        }

        public function replace(RuleSet $draft, array $entries): int
        {
            return 0;
        }

        public function list(RuleSet $set, ListQuery $query): Paginated
        {
            throw new LogicException('not used');
        }

        public function write(RuleSet $draft, ?string $entryId, array $data): string
        {
            throw new LogicException('not used');
        }

        public function delete(RuleSet $draft, string $entryId): void {}

        public function reorder(RuleSet $draft, array $ids): void {}

        public function copy(RuleSet $from, RuleSet $to): void {}

        public function naturalKey(array $entry): string
        {
            return (string) ($entry['name'] ?? '');
        }

        public function validateForPublish(RuleSet $set): array
        {
            return [];
        }
    };
}

const WP09_CONTRACTS_AREA_A = '0193b3a0-7c4e-7a1b-9c3d-0000000a0001';
const WP09_CONTRACTS_AREA_B = '0193b3a0-7c4e-7a1b-9c3d-0000000a0002';

it('has no scope targets of any type while no reader is registered (fail closed)', function (ScopeType $type): void {
    // Since wave 1 the modules tag readers for area, role, doctor and speciality, so the case runs on a container of its own.
    $directory = new ScopeTargetDirectory(new Container);

    expect($directory->search($type, ''))->toBe([])
        ->and($directory->labels($type, [WP09_CONTRACTS_AREA_A]))->toBe([])
        ->and($directory->answers($type))->toBeFalse();
})->with(ScopeType::cases());

it('sends a scope-picker call to the reader of its type, and keeps only the asked ids that are targets', function (): void {
    // On a container of its own, so the role reader a module tags since wave 1 does not answer the role case.
    $container = new Container;
    $container->instance('wp09.reader.area', wp09ContractsReader([ScopeType::Area], [WP09_CONTRACTS_AREA_A => 'Savar', WP09_CONTRACTS_AREA_B => 'Dhamrai']));
    $container->tag(['wp09.reader.area'], ScopeTargets::TAG);
    $directory = new ScopeTargetDirectory($container);

    expect($directory->answers(ScopeType::Area))->toBeTrue()
        ->and($directory->answers(ScopeType::Role))->toBeFalse()
        ->and($directory->search(ScopeType::Area, ' sav '))->toBe([['id' => WP09_CONTRACTS_AREA_A, 'label' => 'Savar']])
        ->and($directory->search(ScopeType::Role, 'sav'))->toBe([])
        ->and($directory->labels(ScopeType::Area, [strtoupper(WP09_CONTRACTS_AREA_A), 'not-an-id']))->toBe([WP09_CONTRACTS_AREA_A => 'Savar']);
});

it('never answers global, holds a search to at most 50, and lets the reader registered last win', function (): void {
    $first = wp09ContractsReader([ScopeType::Area, ScopeType::Global], [WP09_CONTRACTS_AREA_A => 'Savar']);
    app()->instance('wp09.reader.first', $first);
    app()->instance('wp09.reader.last', wp09ContractsReader([ScopeType::Area], [WP09_CONTRACTS_AREA_A => 'Savar'], 'Fake '));
    app()->tag(['wp09.reader.first', 'wp09.reader.last'], ScopeTargets::TAG);
    $directory = app(ScopeTargetDirectory::class);

    expect($directory->answers(ScopeType::Global))->toBeFalse()
        ->and($directory->search(ScopeType::Area, '', 500))->toBe([['id' => WP09_CONTRACTS_AREA_A, 'label' => 'Fake Savar']])
        ->and($first->calls)->toBe([]);
});

it('names nobody a medical lead by default (fail closed)', function (): void {
    $user = User::factory()->kind('staff')->create();

    // Core's default names nobody; Foundation binds the real reader (group B), which names no plain staff user.
    expect((new NoNamedClinicians)->isNamedMedicalLead($user->id))->toBeFalse()
        ->and(app(NamedClinicians::class)->isNamedMedicalLead($user->id))->toBeFalse();
});

it('answers 404 for a rule-set kind no handler is registered for, and reaches a registered one', function (): void {
    // Since wave 1 the modules register a handler for every kind, so the case runs on a container of its own.
    $container = new Container;
    $service = app()->makeWith(RuleSetService::class, ['app' => $container]);
    expect(fn () => $service->entries(RuleSetKind::Helplines))->toThrow(NotFoundHttpException::class);

    $handler = wp09ContractsHandler(RuleSetKind::Helplines);
    $container->instance('wp09.handler.helplines', $handler);
    $container->instance('wp09.handler.hospitals', wp09ContractsHandler(RuleSetKind::Hospitals));
    $container->tag(['wp09.handler.helplines', 'wp09.handler.hospitals'], RuleSetService::ENTRY_HANDLERS);

    expect($service->entries(RuleSetKind::Helplines))->toBe($handler)
        ->and(fn () => $service->entries(RuleSetKind::DangerSigns))->toThrow(NotFoundHttpException::class);
});

it('reaches the handler a module registered for each kind (wave 1)', function (RuleSetKind $kind): void {
    expect(app(RuleSetService::class)->entries($kind)->kind())->toBe($kind);
})->with(RuleSetKind::cases());

describe('RuleSetService::asSystem() (decision 14)', function (): void {
    beforeEach(function (): void {
        $this->seed(SettingDefinitionSeeder::class);
    });

    it('writes as the user on the guard, or as the system actor when nobody is signed in, from the console', function (): void {
        $admin = User::factory()->kind('staff')->create();
        $this->actingAs($admin);
        $withUser = app(RuleSetService::class)->asSystem()->createDraft(RuleSetKind::Hospitals, 'Sample', 'note');

        auth()->logout();
        $withoutUser = app(RuleSetService::class)->asSystem()->createDraft(RuleSetKind::Hospitals, 'Sample', 'note');

        expect($withUser->created_by)->toBe($admin->id)
            ->and($withoutUser->created_by)->toBe(SystemActor::ID)
            ->and(fn () => app(RuleSetService::class)->createDraft(RuleSetKind::Hospitals, 'x', 'y'))->toThrow(LogicException::class, 'signed-in user');
    });

    it('is refused during an HTTP request, whatever the route calls (R23)', function (): void {
        Route::middleware(MarkHttpRequest::class)->get('/_test/rule-sets-as-system', function () {
            app(RuleSetService::class)->asSystem()->createDraft(RuleSetKind::Hospitals, 'From a route', 'note');

            return response('written');
        });
        $this->withoutExceptionHandling();

        expect(fn () => $this->get('/_test/rule-sets-as-system'))->toThrow(LogicException::class, 'never during an HTTP request');
    });
});
