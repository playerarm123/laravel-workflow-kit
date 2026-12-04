<?php

use App\Application\Audit\AuditLog;
use App\Domain\Shared\Ports\IdGenerator;
use App\Domain\Shared\ValueObjects\Money;
use App\Infra\Audit\DatabaseAuditLog;
use App\Models\AuditEntry;
use Composer\Autoload\ClassLoader;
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
 * a grade, a note, a price, and a date no form asks for, which starts as null.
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

    foreach (['Hamper', 'Basket', 'Pannier'] as $aggregate) {
        File::delete([
            app_path("Infra/Persistence/Eloquent/Repositories/Eloquent{$aggregate}Repository.php"),
            app_path("Infra/Logging/EntityPayloads/{$aggregate}LogPayload.php"),
            base_path("tests/Feature/Infra/Persistence/Eloquent/Repositories/Eloquent{$aggregate}RepositoryTest.php"),
            app_path("Models/SamplingCrud{$aggregate}.php"),
            database_path("factories/SamplingCrud{$aggregate}Factory.php"),
        ]);
    }

    File::delete(base_path(StructureFiles::DIRECTORY.'/'.SAMPLING_CRUD_CONTEXT.'.json'));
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
