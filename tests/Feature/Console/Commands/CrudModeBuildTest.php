<?php

use App\Application\Audit\AuditLog;
use App\Domain\Shared\Ports\IdGenerator;
use App\Domain\Shared\ValueObjects\Money;
use App\Infra\Audit\DatabaseAuditLog;
use App\Models\AuditEntry;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureCrud;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureFiles;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureMarkers;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructurePlanner;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureReader;

/**
 * The scratch context of this file. It carries `Sampling`, so no Architecture check reads it, and
 * differs from every other test file's. A class loads once per process, so each case that loads
 * an entity names its own aggregate.
 */
const SAMPLING_CRUD_CONTEXT = 'SamplingCrudMode';

function samplingCrudModeMigrations(): string
{
    return storage_path('framework/testing/'.SAMPLING_CRUD_CONTEXT.'-migrations');
}

/**
 * A CRUD aggregate as the screen designs one (structure.md, "CRUD mode"): a label, a unique code,
 * a grade, a note, a price, and a date no form asks for, which starts as null. Its list shows all
 * but the note, searches the code and the label, sorts by the label, the price and the grade, and
 * filters by the grade.
 *
 * @return array<string, mixed>
 */
function samplingCrudModeManifest(string $aggregate): array
{
    $context = SAMPLING_CRUD_CONTEXT;
    $grade = "{$aggregate}Grade";

    return [
        'context' => $context,
        'aggregates' => [$aggregate => ['children' => [], 'repository' => true, 'crud' => ['access' => 'signed-in']]],
        'services' => [],
        'applicationServices' => [],
        'ports' => [],
        'useCases' => [
            "Create{$aggregate}" => ['shape' => 'command', 'returns' => 'string', 'creates' => true, 'query' => false, 'repositories' => [$aggregate], 'fields' => ['label' => 'string', 'code' => 'string', 'grade' => "{$context}/{$aggregate}/{$grade}", 'note' => '?string', 'price' => 'Shared/Money']],
            "Update{$aggregate}" => ['shape' => 'command', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => [$aggregate], 'fields' => ['id' => 'string', 'label' => 'string', 'grade' => "{$context}/{$aggregate}/{$grade}", 'note' => '?string', 'price' => 'Shared/Money']],
            "Delete{$aggregate}" => ['shape' => 'plain', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => [$aggregate]],
            'List'.Str::plural($aggregate) => ['shape' => 'command-result', 'returns' => 'result', 'creates' => false, 'query' => true, 'repositories' => [], 'fields' => ['grade' => 'string'], 'row' => samplingCrudModeRow($aggregate), 'searchable' => ['code', 'label'], 'sortable' => ['created_at', 'grade', 'label', 'price']],
        ],
        'enums' => [$grade => ['aggregate' => $aggregate, 'backing' => 'string', 'cases' => ['Top' => 'top', 'Low' => 'low'], 'transitions' => null]],
        'valueObjects' => [],
        'exceptions' => [],
        'entities' => [
            $aggregate => [
                'aggregate' => $aggregate,
                'state' => ['label' => 'string', 'code' => 'string', 'grade' => $grade, 'note' => '?string', 'price' => 'Shared/Money', 'packedOn' => '?Shared/CalendarDate'],
                'behaviours' => ['update' => ['params' => ['label' => 'string', 'grade' => $grade, 'note' => '?string', 'price' => 'Shared/Money'], 'throws' => []]],
                'assertions' => [],
                'table' => [
                    'name' => 'sampling_crud_'.Str::snake(Str::plural($aggregate)),
                    'model' => "SamplingCrud{$aggregate}",
                    'columns' => [
                        'label' => ['type' => 'string', 'length' => 120],
                        'code' => ['type' => 'string', 'length' => 40, 'unique' => true],
                        'grade' => ['type' => 'string', 'length' => 10, 'enum' => $grade],
                        'note' => ['type' => 'text', 'nullable' => true, 'comment' => 'null means no note was written'],
                        'price' => ['type' => 'unsignedBigInteger'],
                        'packed_on' => ['type' => 'date', 'nullable' => true, 'comment' => 'null means not packed yet'],
                    ],
                    'foreignKeys' => [],
                    'indexes' => [],
                    'timestamps' => true,
                    'softDeletes' => false,
                ],
            ],
        ],
        'tables' => [],
    ];
}

/**
 * The row of the scratch aggregate's list, as its use case writes it.
 *
 * @return array<string, string>
 */
function samplingCrudModeRow(string $aggregate): array
{
    $context = SAMPLING_CRUD_CONTEXT;

    return ['id' => 'string', 'label' => 'string', 'code' => 'string', 'grade' => "{$context}/{$aggregate}/{$aggregate}Grade", 'price' => 'Shared/Money', 'packedOn' => '?Shared/CalendarDate', 'createdAt' => 'string'];
}

/**
 * The arguments kit:apply hands each CRUD step of the scratch aggregate, as the planner plans them.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function samplingCrudModeSteps(): array
{
    $planner = new StructurePlanner(new StructureReader(base_path(), samplingCrudModeMigrations()), new StructureFiles(base_path()), new StructureMarkers(base_path()));
    $steps = [];

    foreach ($planner->steps([SAMPLING_CRUD_CONTEXT]) as $step) {
        $steps[$step['title']] = [$step['state'], $step['state'] === StructurePlanner::WAITING ? (string) $step['reason'] : StructurePlanner::describe($step)];
    }

    return $steps;
}

/**
 * Forgets the classes Composer was asked for before they were written, as kit:apply does between
 * its steps: a miss is remembered for the rest of the process otherwise.
 */
function forgetSamplingCrudModeMisses(): void
{
    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        Closure::bind(fn () => $this->missingClasses = [], $loader, ClassLoader::class)();
    }
}

function samplingCrudModeEntityTest(string $aggregate): string
{
    return base_path('tests/Unit/Domain/'.SAMPLING_CRUD_CONTEXT."/{$aggregate}/{$aggregate}EntityTest.php");
}

function forgetSamplingCrudMode(): void
{
    File::deleteDirectory(app_path('Domain/'.SAMPLING_CRUD_CONTEXT));
    File::deleteDirectory(app_path('Application/'.SAMPLING_CRUD_CONTEXT));
    File::deleteDirectory(base_path('tests/Unit/Domain/'.SAMPLING_CRUD_CONTEXT));
    File::deleteDirectory(base_path('tests/Feature/Application/'.SAMPLING_CRUD_CONTEXT));
    File::deleteDirectory(samplingCrudModeMigrations());

    foreach (['Hamper', 'Basket', 'Pannier', 'Bushel', 'Creel', 'Firkin'] as $aggregate) {
        $items = Str::plural($aggregate);
        File::delete([
            app_path("Infra/Persistence/Eloquent/Queries/EloquentList{$items}Query.php"),
            base_path("tests/Feature/Infra/Persistence/Eloquent/Queries/EloquentList{$items}QueryTest.php"),
            app_path("Infra/Persistence/Eloquent/Repositories/Eloquent{$aggregate}Repository.php"),
            app_path("Infra/Logging/EntityPayloads/{$aggregate}LogPayload.php"),
            base_path("tests/Feature/Infra/Persistence/Eloquent/Repositories/Eloquent{$aggregate}RepositoryTest.php"),
            app_path("Models/SamplingCrud{$aggregate}.php"),
            database_path("factories/SamplingCrud{$aggregate}Factory.php"),
        ]);
    }

    File::delete(base_path(StructureFiles::DIRECTORY.'/'.SAMPLING_CRUD_CONTEXT.'.json'));
    File::delete((new StructureFiles(base_path()))->resourcePath('SamplingCrudBushel'));
    File::delete(resource_path('js/types/bushel.ts'));
    File::deleteDirectory(resource_path('js/components/bushel'));
    File::deleteDirectory(resource_path('js/pages/bushels'));
    File::deleteDirectory(base_path('tests/Browser/Bushels'));
    rewriteSharedFile(resource_path('js/types/index.ts'), fn (string $barrel): string => str_replace("export type * from './bushel';\n", '', $barrel));
}

/**
 * Runs the generators of a CRUD aggregate with the arguments the planner hands them, in the order
 * kit:apply runs them. The planner itself is left out: it loads the entity before its state is
 * built, and a class loads once per process.
 */
function buildSamplingCrudMode(string $aggregate): void
{
    $context = SAMPLING_CRUD_CONTEXT;
    $domain = "{$context}/{$aggregate}";
    $manifest = samplingCrudModeManifest($aggregate);
    $table = $manifest['entities'][$aggregate]['table']['name'];
    $audit = ['--audit' => ['code:string', "grade:{$aggregate}Grade", 'price:Shared/Money']];
    $created = ['--create-field' => ['label:string', 'code:string', "grade:{$aggregate}Grade", 'note:?string', 'price:Shared/Money']];
    $fields = ['label:string', "grade:{$domain}/{$aggregate}Grade", 'note:?string', 'price:Shared/Money'];

    (new StructureFiles(base_path()))->write($manifest);

    test()->artisan('make:enum', ['name' => "{$aggregate}Grade", '--domain' => $domain, '--string' => true, '--case' => ['Top=top', 'Low=low']])->assertSuccessful();
    test()->artisan('make:entity', ['name' => $aggregate, '--domain' => $domain])->assertSuccessful();

    foreach ($manifest['entities'][$aggregate]['state'] as $property => $type) {
        test()->artisan('make:entity-state', ['entity' => $aggregate, '--domain' => $domain, '--field' => ["{$property}:{$type}"], '--on-create' => $property === 'packedOn' ? 'null' : 'param'])->assertSuccessful();
    }

    test()->artisan('make:entity-method', ['entity' => $aggregate, 'method' => 'update', '--domain' => $domain, '--param' => ['label:string', "grade:{$aggregate}Grade", 'note:?string', 'price:Shared/Money'], '--assigns' => true])->assertSuccessful();
    test()->artisan('make:table-migration', ['table' => $table, '--path' => samplingCrudModeMigrations()])->assertSuccessful();
    test()->artisan('make:table-model', ['table' => $table])->assertSuccessful();
    test()->artisan('make:eloquent-repository', ['name' => $aggregate, '--domain' => $domain, '--model' => "SamplingCrud{$aggregate}", '--delete' => 'hard'])->assertSuccessful();
    test()->artisan('make:repository-mapping', ['aggregate' => $aggregate, '--domain' => $domain])->assertSuccessful();
    test()->artisan('make:use-case', ['name' => "Create{$aggregate}", '--domain' => $context, '--command' => true, '--creates' => true, '--repo' => $aggregate, '--field' => ['label:string', 'code:string', ...array_slice($fields, 1)], '--crud' => 'create', ...$audit])->assertSuccessful();
    test()->artisan('make:use-case', ['name' => "Update{$aggregate}", '--domain' => $context, '--command' => true, '--repo' => $aggregate, '--field' => ['id:string', ...$fields], '--crud' => 'update', ...$audit, ...$created])->assertSuccessful();
    test()->artisan('make:use-case', ['name' => "Delete{$aggregate}", '--domain' => $context, '--plain' => true, '--repo' => $aggregate, '--crud' => 'delete', ...$audit, ...$created])->assertSuccessful();
    test()->artisan('make:use-case', ['name' => 'List'.Str::plural($aggregate), '--domain' => $context, '--query' => true, '--field' => ['grade:string'], ...samplingCrudModeListOptions($aggregate)])->assertSuccessful();
}

/**
 * The options kit:apply hands the scratch aggregate's list, as the planner plans them.
 *
 * @return array<string, string|list<string>>
 */
function samplingCrudModeListOptions(string $aggregate): array
{
    return [
        '--model' => "SamplingCrud{$aggregate}",
        '--row' => array_map(fn (string $key, string $type): string => "{$key}:{$type}", array_keys(samplingCrudModeRow($aggregate)), samplingCrudModeRow($aggregate)),
        '--searchable' => ['code', 'label'],
        '--sortable' => ['grade', 'label', 'price'],
        '--filter' => ['grade:'.SAMPLING_CRUD_CONTEXT."/{$aggregate}/{$aggregate}Grade"],
    ];
}

beforeEach(fn () => forgetSamplingCrudMode());

afterEach(fn () => forgetSamplingCrudMode());

describe('CRUD mode', function () {
    it('holds the same personal keys as the audit-log check', function () {
        $spec = File::get(dirname(__DIR__, 3).'/Architecture/AuditLogTest.php');

        preg_match("/'personal_keys' => \\[([^\\]]*)\\]/", $spec, $match);

        expect(array_map(fn (string $key): string => trim($key, " '"), explode(',', $match[1] ?? '')))->toBe(StructureCrud::PERSONAL_KEYS);
    });

    it('builds an aggregate whose handlers create, change and delete it, each with its audit entry', function () {
        buildSamplingCrudMode('Hamper');
        forgetSamplingCrudModeMisses();

        foreach (glob(samplingCrudModeMigrations().'/*.php') ?: [] as $file) {
            (require $file)->up();
        }

        $context = SAMPLING_CRUD_CONTEXT;
        $domain = "App\\Domain\\{$context}\\Hamper";
        $useCases = "App\\Application\\{$context}\\UseCases";
        app()->bind("{$domain}\\HamperRepository", 'App\\Infra\\Persistence\\Eloquent\\Repositories\\EloquentHamperRepository');
        app()->bind(AuditLog::class, DatabaseAuditLog::class);
        app()->instance(IdGenerator::class, new class implements IdGenerator
        {
            public function next(): string
            {
                return (string) Str::uuid7();
            }
        });
        $grade = "{$domain}\\Enums\\HamperGrade";
        $repository = app("{$domain}\\HamperRepository");

        $id = app("{$useCases}\\CreateHamper\\CreateHamperHandler")(new ("{$useCases}\\CreateHamper\\CreateHamperCommand")(
            label: 'Picnic',
            code: 'H-1',
            grade: $grade::Top,
            note: null,
            price: Money::from(1250),
        ));
        $created = $repository->getById($id);

        expect($created->label())->toBe('Picnic')
            ->and($created->grade())->toBe($grade::Top)
            ->and($created->price())->toEqual(Money::from(1250))
            ->and($created->packedOn())->toBeNull();

        app("{$useCases}\\UpdateHamper\\UpdateHamperHandler")(new ("{$useCases}\\UpdateHamper\\UpdateHamperCommand")(
            id: $id,
            label: 'Larger picnic',
            grade: $grade::Low,
            note: 'with a lid',
            price: Money::from(3000),
        ));
        $changed = $repository->getById($id);

        expect($changed->label())->toBe('Larger picnic')
            ->and($changed->code())->toBe('H-1')
            ->and($changed->note())->toBe('with a lid')
            ->and($changed->price())->toEqual(Money::from(3000));

        app("{$useCases}\\DeleteHamperHandler")($id);

        expect($repository->findById($id))->toBeNull()
            ->and(AuditEntry::query()->orderBy('occurred_at')->orderBy('id')->get()->map(fn (AuditEntry $entry): array => [$entry->event, $entry->subject_id, $entry->data])->all())->toEqualCanonicalizing([
                ['hamper.created', $id, ['code' => 'H-1', 'grade' => 'top', 'price' => '12.50']],
                ['hamper.changed', $id, ['code' => 'H-1', 'grade' => 'low', 'price' => '30.00']],
                ['hamper.deleted', $id, ['code' => 'H-1', 'grade' => 'low', 'price' => '30.00']],
            ]);

        $written = [
            app_path("Domain/{$context}/Hamper/HamperEntity.php"),
            app_path("Domain/{$context}/Hamper/HamperRepository.php"),
            app_path('Infra/Persistence/Eloquent/Repositories/EloquentHamperRepository.php'),
            app_path("Application/{$context}/UseCases"),
            samplingCrudModeEntityTest('Hamper'),
            base_path("tests/Feature/Application/{$context}"),
            base_path('tests/Feature/Infra/Persistence/Eloquent/Repositories/EloquentHamperRepositoryTest.php'),
        ];
        $pint = Process::path(base_path())->run([base_path('vendor/bin/pint'), '--test', ...$written]);

        expect($pint->successful())->toBeTrue($pint->output());
    });

    it('builds a list that filters, sorts and sends each row as its design says, and reads back as designed', function () {
        buildSamplingCrudMode('Bushel');
        forgetSamplingCrudModeMisses();

        foreach (glob(samplingCrudModeMigrations().'/*.php') ?: [] as $file) {
            (require $file)->up();
        }

        $context = SAMPLING_CRUD_CONTEXT;
        $list = "App\\Application\\{$context}\\UseCases\\ListBushels";
        $model = 'App\\Models\\SamplingCrudBushel';
        $grade = "App\\Domain\\{$context}\\Bushel\\Enums\\BushelGrade";
        app()->bind("{$list}\\ListBushelsQuery", 'App\\Infra\\Persistence\\Eloquent\\Queries\\EloquentListBushelsQuery');
        $handler = app("{$list}\\ListBushelsHandler");
        $command = "{$list}\\ListBushelsCommand";

        $low = $model::factory()->create(['label' => 'Bran', 'grade' => $grade::Low, 'price' => 125050, 'packed_on' => '2026-03-04', 'created_at' => '2026-03-01 09:00:00']);
        $top = $model::factory()->create(['label' => 'Apple', 'grade' => $grade::Top, 'price' => 900, 'packed_on' => null, 'created_at' => '2026-03-02 09:00:00']);
        $ids = fn ($result): array => array_map(fn ($row): string => $row->id, $result->bushels->items());

        expect($ids($handler(new $command)))->toBe([$top->id, $low->id])
            ->and($ids($handler(new $command(grade: 'low'))))->toBe([$low->id])
            ->and($ids($handler(new $command(grade: 'unknown'))))->toBe([$top->id, $low->id])
            ->and($ids($handler(new $command(sort: 'label', direction: 'asc'))))->toBe([$top->id, $low->id])
            ->and($ids($handler(new $command(sort: 'price', direction: 'desc'))))->toBe([$low->id, $top->id])
            ->and($ids($handler(new $command(sort: 'grade', direction: 'asc'))))->toBe([$low->id, $top->id])
            ->and($handler(new $command(grade: 'top'))->filters)->toBe(['search' => '', 'grade' => 'top', 'created_from' => null, 'created_to' => null])
            ->and($handler(new $command(grade: 'low'))->bushels->items()[0]->toArray())->toBe([
                'id' => $low->id,
                'label' => 'Bran',
                'code' => $low->code,
                'grade' => 'low',
                'price' => '1250.50',
                'packed_on' => '2026-03-04',
                'created_at' => $low->created_at->toIso8601String(),
            ]);

        $read = (new StructureReader(base_path(), samplingCrudModeMigrations()))->read($context)['useCases']['ListBushels'];
        $designed = samplingCrudModeManifest('Bushel')['useCases']['ListBushels'];

        expect($read['row'] ?? null)->toBe($designed['row'])
            ->and($read['searchable'] ?? null)->toBe($designed['searchable'])
            ->and($read['sortable'] ?? null)->toBe($designed['sortable'])
            ->and($read['fields'] ?? null)->toBe($designed['fields']);

        (new StructureFiles(base_path()))->writeResource(['resource' => 'SamplingCrudBushel', 'model' => 'SamplingCrudBushel', 'controller' => ['index' => ["{$context}/ListBushels"]], 'actions' => [], 'policy' => ['viewAny'], 'pages' => ['bushels/index' => 'table']]);
        $planner = new StructurePlanner(new StructureReader(base_path(), samplingCrudModeMigrations()), new StructureFiles(base_path()), new StructureMarkers(base_path()));
        $pageStep = collect($planner->steps([$context], ['SamplingCrudBushel']))->firstWhere('title', 'list page bushels/index');

        expect($pageStep['state'] ?? null)->toBe(StructurePlanner::READY)
            ->and(StructurePlanner::describe($pageStep))->toBe("php artisan make:list-page ListBushels --domain={$context} --crud");

        test()->artisan('make:list-page', ['name' => 'ListBushels', '--domain' => $context, '--crud' => true])->assertSuccessful();

        expect(File::get(resource_path('js/pages/bushels/index.tsx')))
            ->toContain("import { formatCalendarDate, formatDateTime } from '@/lib/dates';")
            ->toContain("import { formatMoney } from '@/lib/numbers';")
            ->toContain('const { t, locale, timezone, currency } = useTranslation();')
            ->toContain("columnHelper.accessor('label', { header: 'bushels.label' }),")
            ->toContain("header: 'bushels.code',\n            enableSorting: false,\n        }),")
            ->toContain('cell: (info) => t(`bushels.grade.${info.getValue()}`),')
            ->toContain('cell: (info) => formatMoney(info.getValue(), locale, currency),')
            ->toContain("return value === null ? '' : formatCalendarDate(value, locale);")
            ->toContain('cell: (info) => formatDateTime(info.getValue(), locale, timezone),');

        $written = [
            app_path("Application/{$context}/UseCases/ListBushels"),
            app_path("Application/{$context}/BushelListSort.php"),
            app_path('Infra/Persistence/Eloquent/Queries/EloquentListBushelsQuery.php'),
            base_path('tests/Feature/Infra/Persistence/Eloquent/Queries/EloquentListBushelsQueryTest.php'),
        ];
        $pint = Process::path(base_path())->run([base_path('vendor/bin/pint'), '--test', ...$written]);

        expect($pint->successful())->toBeTrue($pint->output());
    });

    it('searches the columns its design names', function () {
        buildSamplingCrudMode('Firkin');
        forgetSamplingCrudModeMisses();

        foreach (glob(samplingCrudModeMigrations().'/*.php') ?: [] as $file) {
            (require $file)->up();
        }

        $list = 'App\\Application\\'.SAMPLING_CRUD_CONTEXT.'\\UseCases\\ListFirkins';
        $model = 'App\\Models\\SamplingCrudFirkin';
        app()->bind("{$list}\\ListFirkinsQuery", 'App\\Infra\\Persistence\\Eloquent\\Queries\\EloquentListFirkinsQuery');
        $kept = $model::factory()->create(['label' => 'Oak firkin', 'code' => 'F-1']);
        $model::factory()->create(['label' => 'Pine cask', 'code' => 'C-2']);
        $search = fn (string $text): array => array_map(fn ($row): string => $row->id, app("{$list}\\ListFirkinsHandler")(new ("{$list}\\ListFirkinsCommand")(search: $text))->firkins->items());

        expect($search('oak'))->toBe([$kept->id])
            ->and($search('F-1'))->toBe([$kept->id]);
    })->skip(fn (): bool => DB::connection()->getDriverName() === 'sqlite', 'applySearch() compares with ILIKE or LIKE, which SQLite does not speak');

    it('writes the list\'s Row, Sort, Criteria, handler, adapter and its test from the design, with nothing left to fill in', function () {
        buildSamplingCrudMode('Creel');
        $context = SAMPLING_CRUD_CONTEXT;
        $useCase = app_path("Application/{$context}/UseCases/ListCreels");

        expect(File::get("{$useCase}/CreelListRow.php"))
            ->toContain("use App\\Domain\\{$context}\\Creel\\Enums\\CreelGrade;\nuse App\\Domain\\Shared\\ValueObjects\\CalendarDate;\nuse App\\Domain\\Shared\\ValueObjects\\Money;\nuse Illuminate\\Contracts\\Support\\Arrayable;")
            ->toContain("        public readonly string \$id,\n        public readonly string \$label,\n        public readonly string \$code,\n        public readonly CreelGrade \$grade,\n        public readonly Money \$price,\n        public readonly ?CalendarDate \$packedOn,\n        public readonly string \$createdAt,\n    ) {}")
            ->toContain('     * @return array{id: string, label: string, code: string, grade: string, price: string, packed_on: string|null, created_at: string}')
            ->toContain("            'grade' => \$this->grade->value,\n            'price' => \$this->price->toMajorUnit(),\n            'packed_on' => \$this->packedOn?->toString(),\n            'created_at' => \$this->createdAt,")
            ->and(File::get(app_path("Application/{$context}/CreelListSort.php")))
            ->toContain("    case CreatedAt = 'created_at';\n    case Grade = 'grade';\n    case Label = 'label';\n    case Price = 'price';")
            ->and(File::get("{$useCase}/ListCreelsCriteria.php"))
            ->toContain("        public readonly ?CreelGrade \$grade,\n        public readonly DateRange \$createdAt,")
            ->toContain('     * @return array{search: string, grade: string|null, created_from: string|null, created_to: string|null}')
            ->toContain("            'grade' => \$this->grade?->value,\n            ...\$this->createdAt->toFilters(),")
            ->and(File::get("{$useCase}/ListCreelsHandler.php"))
            ->toContain("            grade: CreelGrade::tryFrom(\$command->grade),\n            createdAt:")
            ->toContain("use App\\Domain\\{$context}\\Creel\\Enums\\CreelGrade;")
            ->and(File::get(app_path('Infra/Persistence/Eloquent/Queries/EloquentListCreelsQuery.php')))
            ->not->toContain('//')
            ->toContain("    private const SEARCHABLE_COLUMNS = [\n        'sampling_crud_creels.code',\n        'sampling_crud_creels.label',\n    ];")
            ->toContain("            ->when(\$criteria->grade, fn (Builder \$query, CreelGrade \$grade) => \$query->where('sampling_crud_creels.grade', \$grade->value))")
            ->toContain("            CreelListSort::Price => 'sampling_crud_creels.price',")
            ->toContain("            price: Money::from(\$samplingCrudCreel->price),\n            packedOn: \$samplingCrudCreel->packed_on === null ? null : CalendarDate::fromString(\$samplingCrudCreel->packed_on->toDateString()),\n            createdAt: \$samplingCrudCreel->created_at?->toIso8601String() ?? '',")
            ->and(File::get(base_path('tests/Feature/Infra/Persistence/Eloquent/Queries/EloquentListCreelsQueryTest.php')))
            ->not->toContain('->todo()')
            ->toContain("    grade: \$overrides['grade'] ?? null,\n    createdAt:")
            ->toContain("    seedMatching: fn (string \$text) => SamplingCrudCreel::factory()->create(['code' => \$text]),\n);")
            ->toContain("expect(array_keys(\$row->toArray()))->toBe(['id', 'label', 'code', 'grade', 'price', 'packed_on', 'created_at']);")
            ->toContain("        \$kept = SamplingCrudCreel::factory()->create(['grade' => CreelGrade::Low]);\n        SamplingCrudCreel::factory()->create(['grade' => CreelGrade::Top]);\n\n        expect(\$ids(['grade' => CreelGrade::Low]))->toBe([\$kept->id]);")
            ->toContain("        \$first = SamplingCrudCreel::factory()->create(['price' => 1]);\n        \$second = SamplingCrudCreel::factory()->create(['price' => 2]);")
            ->toContain("        expect(\$ids(['sort' => CreelListSort::Label, 'direction' => 'asc']))->toBe([\$first->id, \$second->id])")
            ->and(File::get(base_path("tests/Feature/Application/{$context}/UseCases/ListCreels/ListCreelsHandlerTest.php")))
            ->not->toContain('->todo()')
            ->toContain("        \$result = (\$this->handler)(new ListCreelsCommand(sort: 'grade', direction: 'asc', search: '  ', grade: 'low', perPage: '25'));")
            ->toContain("            ->and(\$result->filters)->toBe(['search' => '', 'grade' => 'low', 'created_from' => null, 'created_to' => null])")
            ->toContain("        \$result = (\$this->handler)(new ListCreelsCommand(sort: 'unknown', direction: 'up', grade: 'unknown', perPage: '7'));");

        test()->artisan('make:use-case', ['name' => 'ListCreelBoxes', '--domain' => $context, '--query' => true, '--row' => ['id:string']])
            ->expectsOutputToContain('--row reads each key from the table a context manifest designs for CreelBox: design it first')
            ->assertFailed();

        foreach ([
            [['--row' => ['label:string']], '--row starts with id:string, the key every row carries.'],
            [['--row' => ['id:string', 'weight:int']], 'The row key weight has no column weight in sampling_crud_creels.'],
            [['--row' => ['id:string', 'label:string'], '--searchable' => ['grade']], '--searchable=grade is no text column of sampling_crud_creels'],
            [['--row' => ['id:string', 'label:string'], '--sortable' => ['price']], '--sortable=price is no key of the row'],
            [['--row' => ['id:string'], '--field' => ['grade:string']], "The Command's grade settles into nothing: pass --filter=grade:Context/Aggregate/Enum."],
            [['--row' => ['id:string'], '--filter' => ["grade:{$context}/Creel/CreelGrade"]], 'The filter grade arrives through the Command: pass --field=grade:string too.'],
        ] as [$options, $message]) {
            test()->artisan('make:use-case', ['name' => 'ListCreels', '--domain' => $context, '--query' => true, '--model' => 'SamplingCrudCreel', '--force' => true, ...$options])
                ->expectsOutputToContain($message)
                ->assertFailed();
        }
    });

    it('writes create() from the create form, and real cases in the entity\'s Unit test instead of todos', function () {
        buildSamplingCrudMode('Basket');
        $code = File::get(app_path('Domain/'.SAMPLING_CRUD_CONTEXT.'/Basket/BasketEntity.php'));

        expect($code)
            ->toContain("    public static function create(\n        string \$id,\n        string \$label,\n        string \$code,\n        BasketGrade \$grade,\n        ?string \$note,\n        Money \$price,\n    ): self {\n        return new self(\n            id: \$id,\n            label: \$label,\n            code: \$code,\n            grade: \$grade,\n            note: \$note,\n            price: \$price,\n            packedOn: null,\n        );\n    }")
            ->toContain("    public function update(string \$label, BasketGrade \$grade, ?string \$note, Money \$price): void\n    {\n        \$this->label = \$label;\n        \$this->grade = \$grade;\n        \$this->note = \$note;\n        \$this->price = \$price;\n    }")
            ->and(File::get(samplingCrudModeEntityTest('Basket')))
            ->not->toContain('->todo()')
            ->toContain("        \$this->created = [\n            'id' => '0199a000-0000-7000-8000-000000000001',\n            'label' => 'A1',\n            'code' => 'A1',\n            'grade' => BasketGrade::Top,\n            'note' => 'A1',\n            'price' => Money::from(1000),\n        ];")
            ->toContain("            'packedOn' => CalendarDate::of(2026, 1, 15),\n        ];")
            ->toContain("        it('starts with no packedOn', function () {\n            expect(BasketEntity::create(...\$this->created)->packedOn())->toBeNull();\n        });")
            ->toContain("        it('carries grade', function () {\n            expect(BasketEntity::reconstitute(...\$this->stored)->grade())->toEqual(BasketGrade::Top);\n        });")
            ->toContain("            \$basket->update(\n                label: 'B2',\n                grade: BasketGrade::Low,\n                note: 'B2',\n                price: Money::from(2500),\n            );")
            ->toContain('use App\Domain\Shared\ValueObjects\CalendarDate;');
    });

    it('writes each handler\'s test as real cases that run it and read back the root and its audit entry', function () {
        buildSamplingCrudMode('Pannier');
        $tests = base_path('tests/Feature/Application/'.SAMPLING_CRUD_CONTEXT.'/UseCases');

        expect(File::get("{$tests}/CreatePannier/CreatePannierHandlerTest.php"))
            ->not->toContain('->todo()')
            ->toContain('use App\Application\\'.SAMPLING_CRUD_CONTEXT.'\UseCases\CreatePannier\CreatePannierCommand;')
            ->toContain("        \$id = (\$this->handler)(new CreatePannierCommand(\n            label: 'A1',\n            code: 'A1',\n            grade: PannierGrade::Top,\n            note: 'A1',\n            price: Money::from(1000),\n        ));")
            ->toContain("        expect(\$entry->event)->toBe('pannier.created')\n            ->and(\$entry->subject_id)->toBe(\$id)\n            ->and(\$entry->data)->toEqual([\n                'code' => \$pannier->code(),\n                'grade' => \$pannier->grade()->value,\n                'price' => \$pannier->price()->toMajorUnit(),\n            ]);")
            ->and(File::get("{$tests}/UpdatePannier/UpdatePannierHandlerTest.php"))
            ->toContain("    app(PannierRepository::class)->save(PannierEntity::create(\n        id: \$this->id,\n        label: 'A1',")
            ->toContain("        (\$this->handler)(new UpdatePannierCommand(\n            id: \$this->id,\n            label: 'B2',")
            ->and(File::get("{$tests}/DeletePannierHandlerTest.php"))
            ->toContain("        (\$this->handler)(\$this->id);\n\n        expect(app(PannierRepository::class)->findById(\$this->id))->toBeNull();")
            ->toContain("toBe('pannier.deleted')")
            ->and(File::get(base_path('tests/Feature/Infra/Persistence/Eloquent/Repositories/EloquentPannierRepositoryTest.php')))
            ->toContain("\$make = fn (): PannierEntity => throw new LogicException('Return a valid, never-saved PannierEntity.');")
            ->toContain('    make: $make,')
            ->toContain("    it('deletes the row and everything the aggregate owns', function () use (\$make) {")
            ->toContain("    it('throws not found from delete when the row no longer exists', function () use (\$make) {");
    });

    it('plans each CRUD step with its options, and waits for the state, update and delete() they use', function () {
        $context = SAMPLING_CRUD_CONTEXT;
        (new StructureFiles(base_path()))->write(samplingCrudModeManifest('Satchel'));
        $before = samplingCrudModeSteps();

        test()->artisan('make:enum', ['name' => 'SatchelGrade', '--domain' => "{$context}/Satchel", '--string' => true, '--case' => ['Top=top', 'Low=low']])->assertSuccessful();
        test()->artisan('make:entity', ['name' => 'Satchel', '--domain' => "{$context}/Satchel"])->assertSuccessful();
        forgetSamplingCrudModeMisses();
        $built = samplingCrudModeSteps();
        forgetSamplingCrudModeMisses();

        foreach (samplingCrudModeManifest('Satchel')['entities']['Satchel']['state'] as $property => $type) {
            test()->artisan('make:entity-state', ['entity' => 'Satchel', '--domain' => "{$context}/Satchel", '--field' => ["{$property}:{$type}"], '--on-create' => $property === 'packedOn' ? 'null' : 'param'])->assertSuccessful();
        }

        $stated = samplingCrudModeSteps();

        expect($before["repository {$context}/Satchel"][0])->toBe(StructurePlanner::WAITING)
            ->and($before["use case {$context}/DeleteSatchel"])->toBe([StructurePlanner::WAITING, 'SatchelEntity is not built yet'])
            ->and($before["use case {$context}/ListSatchels"])->toBe([StructurePlanner::WAITING, "{$context}/Satchel/SatchelGrade is not built yet"])
            ->and($built["use case {$context}/ListSatchels"][1])->toContain('--field=grade:string --model=SamplingCrudSatchel --row=id:string --row=label:string')
            ->and($built["use case {$context}/ListSatchels"][1])->toEndWith("--searchable=code --searchable=label --sortable=grade --sortable=label --sortable=price --filter=grade:{$context}/Satchel/SatchelGrade")
            ->and($built["repository {$context}/Satchel"][1])->toEndWith('--delete=hard')
            ->and($built["state {$context}/Satchel.label"][1])->toEndWith('--field=label:string --on-create=param')
            ->and($built["state {$context}/Satchel.packedOn"][1])->toEndWith("'--field=packedOn:?Shared/CalendarDate' --on-create=null")
            ->and($built["method {$context}/Satchel::update"])->toBe([StructurePlanner::WAITING, 'the state label, grade, note, price it sets comes first'])
            ->and($built["use case {$context}/CreateSatchel"])->toBe([StructurePlanner::WAITING, 'the state label, code, grade, note, price, packedOn comes first'])
            ->and($stated["method {$context}/Satchel::update"][1])->toEndWith('--assigns')
            ->and($stated["use case {$context}/CreateSatchel"][1])->toEndWith('--crud=create --audit=code:string --audit=grade:SatchelGrade --audit=price:Shared/Money')
            ->and($stated["use case {$context}/UpdateSatchel"])->toBe([StructurePlanner::WAITING, 'SatchelEntity::update comes first'])
            ->and($stated["use case {$context}/DeleteSatchel"])->toBe([StructurePlanner::WAITING, 'SatchelRepository does not declare delete() — add it by hand (repositories.md)']);
    });

    it('refuses what it cannot write as CRUD: a null start for a required property, a param the entity does not hold, or a Delete that takes a Command', function () {
        $context = SAMPLING_CRUD_CONTEXT;
        test()->artisan('make:entity', ['name' => 'Trug', '--domain' => "{$context}/Trug"])->assertSuccessful();

        test()->artisan('make:entity-state', ['entity' => 'Trug', '--domain' => "{$context}/Trug", '--field' => ['label:string'], '--on-create' => 'null'])
            ->expectsOutputToContain('Only a nullable property starts as null: pass --on-create=param for label.')
            ->assertFailed();

        test()->artisan('make:entity-method', ['entity' => 'Trug', 'method' => 'update', '--domain' => "{$context}/Trug", '--param' => ['label:string'], '--assigns' => true])
            ->expectsOutputToContain('TrugEntity holds no string $label for --assigns to set: add it to the state first.')
            ->assertFailed();

        test()->artisan('make:use-case', ['name' => 'DeleteTrug', '--domain' => $context, '--command' => true, '--repo' => 'Trug', '--crud' => 'delete'])
            ->expectsOutputToContain('--crud=delete takes the id alone: pass --plain.')
            ->assertFailed();

        expect(File::exists(app_path("Application/{$context}/UseCases/DeleteTrug")))->toBeFalse();
    });

    it('declares a soft delete() whose test asks no read to find the row', function () {
        $context = SAMPLING_CRUD_CONTEXT;

        test()->artisan('make:eloquent-repository', ['name' => 'Hamper', '--domain' => "{$context}/Hamper", '--model' => 'SamplingCrudHamper', '--delete' => 'soft'])->assertSuccessful();

        expect(File::get(base_path('tests/Feature/Infra/Persistence/Eloquent/Repositories/EloquentHamperRepositoryTest.php')))
            ->toContain("    it('soft deletes the row so no read finds it any more', function () use (\$make) {")
            ->toContain('SamplingCrudHamper::withTrashed()->whereKey($entity->id())->exists())->toBeTrue();')
            ->not->toContain('deletes the row and everything the aggregate owns');
    });
});
