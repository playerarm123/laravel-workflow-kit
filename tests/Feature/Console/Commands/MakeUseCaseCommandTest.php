<?php

use App\Application\Concerns\DateRange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureFiles;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureReader;

/**
 * Run make:use-case, answering the payload prompt unless the flags already settle it.
 */
function runMakeUseCase(array $arguments, ?string $carries = 'none'): PendingCommand
{
    $command = test()->artisan('make:use-case', $arguments);

    return $carries === null
        ? $command
        : $command->expectsQuestion('What does this use case carry?', $carries);
}

function useCaseClassPath(string $relative): string
{
    return app_path("Application/Sampling/UseCases/{$relative}.php");
}

function useCaseTestFilePath(string $relative): string
{
    return base_path("tests/Feature/Application/Sampling/UseCases/{$relative}.php");
}

function queryAdapterPath(string $adapter): string
{
    return app_path("Infra/Persistence/Eloquent/Queries/{$adapter}.php");
}

function queryAdapterTestPath(string $adapter): string
{
    return base_path("tests/Feature/Infra/Persistence/Eloquent/Queries/{$adapter}Test.php");
}

/**
 * The Queries folders are real, shared directories, so only the files this file generates
 * are removed — deleting the folders would take another --parallel process's fixtures with
 * them, and eventually the hand written adapters too.
 */
afterEach(function () {
    File::deleteDirectory(app_path('Application/Sampling'));
    File::deleteDirectory(base_path('tests/Feature/Application/Sampling'));

    foreach (['EloquentListSamplingItemQuery', 'EloquentListSamplingItemsQuery', 'EloquentListSamplingLoadablesQuery', 'EloquentListSamplingParcelsQuery', 'EloquentListSamplingBinsQuery', 'EloquentListSamplingLedgersQuery', 'EloquentReadSamplingItemQuery'] as $adapter) {
        File::delete([queryAdapterPath($adapter), queryAdapterTestPath($adapter)]);
    }

    File::delete(app_path('Models/SamplingBin.php'));
    File::delete(base_path(StructureFiles::DIRECTORY.'/SamplingLedgers.json'));
});

/**
 * The code PHP runs, without its comments — what the list-queries rules read.
 */
function codeWithoutComments(string $path): string
{
    $code = '';

    foreach (token_get_all(File::get($path)) as $token) {
        if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= is_array($token) ? $token[1] : $token;
        }
    }

    return $code;
}

it('generates the handler in the use cases root when it carries no payload', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemHandler')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ArchiveSamplingItem/ArchiveSamplingItemHandler')))->toBeFalse();
});

it('builds the handler from the use case handler stub', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->toContain('namespace App\Application\Sampling\UseCases;')
        ->toContain('final class ArchiveSamplingItemHandler')
        ->toContain('public function __invoke(): void')
        ->not->toContain('{{');
});

it('omits the constructor when no repository is given', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->not->toContain('__construct')
        ->not->toContain('use App\Domain');
});

it('injects the given repository as a protected property', function () {
    runMakeUseCase([
        'name' => 'ArchiveSamplingItem',
        '--domain' => 'Sampling',
        '--repo' => 'Sample',
    ])->assertSuccessful();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->toContain('use App\Domain\Sampling\Sample\SampleRepository;')
        ->toContain('protected SampleRepository $repo,');
});

it('strips repository decoration from the given repository name', function () {
    runMakeUseCase([
        'name' => 'ArchiveSamplingItem',
        '--domain' => 'Sampling',
        '--repo' => 'SampleRepository',
    ])->run();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->toContain('protected SampleRepository $repo,')
        ->not->toContain('SampleRepositoryRepository');
});

it('injects the audit log and records inside one transaction when the handler writes', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling', '--repo' => 'SampleItem'])
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->toContain("use App\\Application\\Audit\\AuditLog;\nuse App\\Domain\\Sampling\\SampleItem\\SampleItemRepository;\nuse Illuminate\\Support\\Facades\\DB;")
        ->toContain('protected AuditLog $audit,')
        ->toContain('DB::transaction(function () {')
        ->toContain("// \$this->audit->record('sample_item.changed', \$aggregate);");
});

it('returns the new id from the transaction when a writing handler creates a root', function () {
    runMakeUseCase(['name' => 'CreateSample', '--domain' => 'Sampling', '--command' => true, '--creates' => true, '--repo' => 'Sample'], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('CreateSample/CreateSampleHandler')))
        ->toContain("\$id = \$this->ids->next();\n\n        return DB::transaction(function () use (\$id) {")
        ->toContain("// \$this->audit->record('sample.created', \$aggregate);")
        ->toContain("            return \$id;\n        });");
});

it('gives a handler that writes nothing neither the audit log nor a transaction', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->assertSuccessful();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->not->toContain('AuditLog')
        ->not->toContain('DB::transaction');
});

it('adds the audit case to the test of a handler that writes', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling', '--repo' => 'Sample'])->run();
    runMakeUseCase(['name' => 'ReadSamplingItem', '--domain' => 'Sampling'])->run();

    expect(File::get(useCaseTestFilePath('ArchiveSamplingItemHandlerTest')))
        ->toContain("it('records what it changed in the audit log')->todo();")
        ->not->toContain('{{');

    expect(File::get(useCaseTestFilePath('ReadSamplingItemHandlerTest')))
        ->not->toContain('audit log')
        ->not->toContain('{{');
});

it('nests the handler under its own folder when it carries a command', function () {
    runMakeUseCase(['name' => 'ChangeSample', '--domain' => 'Sampling', '--command' => true], carries: null)
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ChangeSample/ChangeSampleHandler')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ChangeSampleHandler')))->toBeFalse();

    expect(File::get(useCaseClassPath('ChangeSample/ChangeSampleHandler')))
        ->toContain('namespace App\Application\Sampling\UseCases\ChangeSample;')
        ->toContain('public function __invoke(ChangeSampleCommand $command): void');
});

it('creates the command class beside the handler', function () {
    runMakeUseCase(['name' => 'ChangeSample', '--domain' => 'Sampling', '--command' => true], carries: null)->run();

    expect(File::get(useCaseClassPath('ChangeSample/ChangeSampleCommand')))
        ->toContain('namespace App\Application\Sampling\UseCases\ChangeSample;')
        ->toContain('use Spatie\LaravelData\Attributes\WithCast;')
        ->toContain('use Spatie\LaravelData\Casts\EnumCast;')
        ->toContain('final class ChangeSampleCommand extends Data')
        ->not->toContain('{{');
});

it('refuses a result without a command, since only a command handler returns one', function () {
    runMakeUseCase(['name' => 'ReadSamplingItem', '--domain' => 'Sampling', '--result' => true], carries: null)
        ->expectsOutputToContain('A Result comes back only from a Command')
        ->assertFailed();

    expect(File::exists(useCaseClassPath('ReadSamplingItem/ReadSamplingItemHandler')))->toBeFalse()
        ->and(File::exists(useCaseClassPath('ReadSamplingItemHandler')))->toBeFalse();
});

it('creates the result class beside the handler when asked for a command and a result', function () {
    runMakeUseCase(['name' => 'ReadSamplingItem', '--domain' => 'Sampling', '--command' => true, '--result' => true], carries: null)->run();

    expect(File::get(useCaseClassPath('ReadSamplingItem/ReadSamplingItemResult')))
        ->toContain('final class ReadSamplingItemResult extends Data')
        ->toContain('// define the result payload here')
        ->not->toContain('{{');
});

it('injects the id port and returns the new id when the handler creates a root', function () {
    runMakeUseCase(['name' => 'CreateSample', '--domain' => 'Sampling', '--command' => true, '--creates' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('CreateSample/CreateSampleHandler')))
        ->toContain('use App\Domain\Shared\Ports\IdGenerator;')
        ->toContain('protected IdGenerator $ids,')
        ->toContain('public function __invoke(CreateSampleCommand $command): string')
        ->toContain('$id = $this->ids->next();')
        ->toContain('return $id;');
});

it('lets the result carry the new id when the handler creates a root and returns a result', function () {
    runMakeUseCase([
        'name' => 'CreateSample',
        '--domain' => 'Sampling',
        '--command' => true,
        '--result' => true,
        '--creates' => true,
        '--repo' => 'Sample',
    ], carries: null)->assertSuccessful();

    expect(File::get(useCaseClassPath('CreateSample/CreateSampleHandler')))
        ->toContain("use App\Domain\Sampling\Sample\SampleRepository;\nuse App\Domain\Shared\Ports\IdGenerator;")
        ->toContain('public function __invoke(CreateSampleCommand $command): CreateSampleResult')
        ->toContain('$id = $this->ids->next();')
        ->not->toContain('return $id;');
});

it('creates both payloads when asked for a command and a result', function () {
    runMakeUseCase([
        'name' => 'ChangeSample',
        '--domain' => 'Sampling',
        '--command' => true,
        '--result' => true,
    ], carries: null)->assertSuccessful();

    expect(File::get(useCaseClassPath('ChangeSample/ChangeSampleHandler')))
        ->toContain('public function __invoke(ChangeSampleCommand $command): ChangeSampleResult');

    expect(File::exists(useCaseClassPath('ChangeSample/ChangeSampleCommand')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ChangeSample/ChangeSampleResult')))->toBeTrue();
});

it('creates no payload classes unless asked to', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemCommand')))->toBeFalse()
        ->and(File::exists(useCaseClassPath('ArchiveSamplingItemResult')))->toBeFalse();
});

it('strips the handler suffix from the given name', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItemHandler', '--domain' => 'Sampling'])
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemHandler')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ArchiveSamplingItemHandlerHandler')))->toBeFalse();
});

it('always creates the test mirroring the handler namespace', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();
    runMakeUseCase(['name' => 'ChangeSample', '--domain' => 'Sampling', '--command' => true], carries: null)->run();

    expect(File::exists(useCaseTestFilePath('ArchiveSamplingItemHandlerTest')))->toBeTrue()
        ->and(File::exists(useCaseTestFilePath('ChangeSample/ChangeSampleHandlerTest')))->toBeTrue();

    expect(File::get(useCaseTestFilePath('ChangeSample/ChangeSampleHandlerTest')))
        ->toContain('use App\Application\Sampling\UseCases\ChangeSample\ChangeSampleHandler;')
        ->toContain('$this->handler = app(ChangeSampleHandler::class);')
        ->toContain("describe('ChangeSampleHandler'")
        ->not->toContain('{{');
});

it('asks which domain owns the use case when none is given', function () {
    File::ensureDirectoryExists(app_path('Application/Sampling'));

    $this->artisan('make:use-case', ['name' => 'ArchiveSamplingItem'])
        ->expectsQuestion('Which domain owns this use case?', 'Sampling')
        ->expectsQuestion('What does this use case carry?', 'none')
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemHandler')))->toBeTrue();
});

it('offers the domains found under app/Application and app/Domain', function () {
    File::ensureDirectoryExists(app_path('Application/Sampling'));

    expect(domainChoicesOf('make:use-case'))
        ->toContain('Sampling')
        ->toContain('Catalog')
        ->not->toContain('Shared');

    $this->artisan('make:use-case', ['name' => 'ArchiveSamplingItem'])
        ->expectsQuestion('Which domain owns this use case?', 'Sampling')
        ->expectsQuestion('What does this use case carry?', 'none')
        ->assertSuccessful();
});

it('refuses to overwrite an existing handler unless forced', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();

    File::put(useCaseClassPath('ArchiveSamplingItemHandler'), '<?php // hand written');

    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])
        ->assertFailed();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))->toBe('<?php // hand written');

    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling', '--force' => true])
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ArchiveSamplingItemHandler')))
        ->toContain('final class ArchiveSamplingItemHandler');
});

it('leaves an existing payload and test untouched', function () {
    runMakeUseCase(['name' => 'ChangeSample', '--domain' => 'Sampling', '--command' => true], carries: null)->run();

    File::put(useCaseClassPath('ChangeSample/ChangeSampleCommand'), '<?php // hand written');
    File::put(useCaseTestFilePath('ChangeSample/ChangeSampleHandlerTest'), '<?php // hand written');

    runMakeUseCase([
        'name' => 'ChangeSample',
        '--domain' => 'Sampling',
        '--command' => true,
        '--force' => true,
    ], carries: null)->expectsOutputToContain('already exists')->assertSuccessful();

    expect(File::get(useCaseClassPath('ChangeSample/ChangeSampleCommand')))->toBe('<?php // hand written')
        ->and(File::get(useCaseTestFilePath('ChangeSample/ChangeSampleHandlerTest')))->toBe('<?php // hand written');
});

it('warns about a repository that does not exist yet', function () {
    runMakeUseCase([
        'name' => 'ArchiveSamplingItem',
        '--domain' => 'Sampling',
        '--repo' => 'Sample',
    ])
        ->expectsOutputToContain('App\Domain\Sampling\Sample\SampleRepository] does not exist yet')
        ->assertSuccessful();
});

it('asks what the use case carries when neither flag is given', function () {
    $this->artisan('make:use-case', ['name' => 'ChangeSample', '--domain' => 'Sampling'])
        ->expectsChoice('What does this use case carry?', 'both', [
            'none' => 'Nothing, the handler stands alone',
            'command' => 'A command',
            'both' => 'A command and a result',
        ])
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ChangeSample/ChangeSampleCommand')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ChangeSample/ChangeSampleResult')))->toBeTrue();
});

it('honours each answer to the payload prompt', function (string $carries, bool $command, bool $result) {
    runMakeUseCase(['name' => 'ChangeSample', '--domain' => 'Sampling'], carries: $carries)
        ->assertSuccessful();

    $folder = $command || $result ? 'ChangeSample/' : '';

    expect(File::exists(useCaseClassPath($folder.'ChangeSampleHandler')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ChangeSample/ChangeSampleCommand')))->toBe($command)
        ->and(File::exists(useCaseClassPath('ChangeSample/ChangeSampleResult')))->toBe($result);
})->with([
    'none' => ['none', false, false],
    'command only' => ['command', true, false],
    'both' => ['both', true, true],
]);

it('does not ask what the use case carries when a flag is given', function () {
    $this->artisan('make:use-case', ['name' => 'ChangeSample', '--domain' => 'Sampling', '--command' => true])
        ->doesntExpectOutputToContain('What does this use case carry?')
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ChangeSample/ChangeSampleResult')))->toBeFalse();
});

it('skips the payload prompt when told the use case is plain', function () {
    $this->artisan('make:use-case', ['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling', '--plain' => true])
        ->assertSuccessful();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemHandler')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ArchiveSamplingItemCommand')))->toBeFalse()
        ->and(File::exists(useCaseClassPath('ArchiveSamplingItemResult')))->toBeFalse();
});

it('creates the read class a plain handler hands back, at the root of its context', function () {
    $this->artisan('make:use-case', ['name' => 'ShowSamplingItem', '--domain' => 'Sampling', '--plain' => true, '--reads' => 'SamplingItemDetails'])
        ->assertSuccessful();

    $handler = File::get(useCaseClassPath('ShowSamplingItemHandler'));
    $read = File::get(app_path('Application/Sampling/SamplingItemDetails.php'));

    expect($handler)->toContain('use App\\Application\\Sampling\\SamplingItemDetails;')
        ->toContain('public function __invoke(): SamplingItemDetails')
        ->toContain('hand back a SamplingItemDetails')
        ->and($read)->toContain('namespace App\\Application\\Sampling;')
        ->toContain('final class SamplingItemDetails implements Arrayable')
        ->toContain('public readonly string $id,')
        ->toContain("'id' => \$this->id,");
});

it('keeps a read class someone already wrote', function () {
    File::ensureDirectoryExists(app_path('Application/Sampling'));
    File::put(app_path('Application/Sampling/SamplingItemDetails.php'), '<?php // written by hand');

    $this->artisan('make:use-case', ['name' => 'ShowSamplingItem', '--domain' => 'Sampling', '--plain' => true, '--reads' => 'SamplingItemDetails'])
        ->expectsOutputToContain('already exists')
        ->assertSuccessful();

    expect(File::get(app_path('Application/Sampling/SamplingItemDetails.php')))->toBe('<?php // written by hand')
        ->and(File::get(useCaseClassPath('ShowSamplingItemHandler')))->toContain('__invoke(): SamplingItemDetails');
});

it('refuses a read class on a use case that takes a Command', function () {
    $this->artisan('make:use-case', ['name' => 'ShowSamplingItem', '--domain' => 'Sampling', '--command' => true, '--reads' => 'SamplingItemDetails'])
        ->expectsOutputToContain('Only a plain handler hands back a read class.')
        ->assertFailed();

    expect(File::exists(app_path('Application/Sampling/SamplingItemDetails.php')))->toBeFalse()
        ->and(File::exists(useCaseClassPath('ShowSamplingItem/ShowSamplingItemHandler')))->toBeFalse();
});

it('fails instead of guessing the payload when it cannot ask', function () {
    $this->artisan('make:use-case', [
        'name' => 'ArchiveSamplingItem',
        '--domain' => 'Sampling',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Pass --command, --command --result, or --plain.')
        ->assertFailed();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemHandler')))->toBeFalse();
});

it('fails instead of guessing the domain when it cannot ask', function () {
    $this->artisan('make:use-case', [
        'name' => 'ArchiveSamplingItem',
        '--plain' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Pass --domain to name the domain that owns the use case.')
        ->assertFailed();
});

it('creates the read port beside the handler when asked for a query', function () {
    runMakeUseCase([
        'name' => 'ListSamplingItem',
        '--domain' => 'Sampling',
        '--command' => true,
        '--result' => true,
        '--query' => true,
    ], carries: null)->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemQuery')))
        ->toContain('namespace App\Application\Sampling\UseCases\ListSamplingItem;')
        ->toContain('interface ListSamplingItemQuery')
        ->toContain('public function paginate(ListSamplingItemCriteria $criteria): LengthAwarePaginator;')
        ->toContain('@return LengthAwarePaginator<int, SamplingItemListRow>')
        ->not->toContain('{{');
});

it('creates the criteria and the row the port speaks in beside it', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemCriteria')))
        ->toContain('namespace App\Application\Sampling\UseCases\ListSamplingItem;')
        ->toContain('final class ListSamplingItemCriteria')
        ->toContain('use App\Application\Sampling\SamplingItemListSort;')
        ->toContain('use SortsAList;')
        ->toContain('public readonly SamplingItemListSort $sort,')
        ->toContain('public function toFilters(): array')
        ->not->toContain('{{');

    expect(File::get(useCaseClassPath('ListSamplingItem/SamplingItemListRow')))
        ->toContain('namespace App\Application\Sampling\UseCases\ListSamplingItem;')
        ->toContain('final class SamplingItemListRow implements Arrayable')
        ->toContain('public function toArray(): array')
        ->not->toContain('{{');
});

it('creates the sort enum at the context level, named like the row', function () {
    runMakeUseCase(['name' => 'ListSamplingItems', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(app_path('Application/Sampling/SamplingItemListSort.php')))
        ->toContain('namespace App\Application\Sampling;')
        ->toContain('enum SamplingItemListSort: string')
        ->toContain('public static function fromInput(string $value): self')
        ->not->toContain('{{')
        ->and(File::exists(useCaseClassPath('ListSamplingItems/SamplingItemListSort')))->toBeFalse();
});

it('names the sort after the use case when it is not a list', function () {
    runMakeUseCase(['name' => 'ReadSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::exists(app_path('Application/Sampling/ReadSamplingItemSort.php')))->toBeTrue()
        ->and(File::get(useCaseClassPath('ReadSamplingItem/ReadSamplingItemCriteria')))
        ->toContain('public readonly ReadSamplingItemSort $sort,');
});

it('keeps a sort enum that already exists, since two lists may share one', function () {
    File::ensureDirectoryExists(app_path('Application/Sampling'));
    File::put(app_path('Application/Sampling/SamplingItemListSort.php'), '<?php // hand written sort');

    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->expectsOutputToContain('Sort [App\Application\Sampling\SamplingItemListSort] already exists.')
        ->assertSuccessful();

    expect(File::get(app_path('Application/Sampling/SamplingItemListSort.php')))->toBe('<?php // hand written sort');
});

it('generates a sort and a criteria that load and settle as written', function () {
    runMakeUseCase(['name' => 'ListSamplingLoadables', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    $sort = 'App\Application\Sampling\SamplingLoadableListSort';
    $criteria = 'App\Application\Sampling\UseCases\ListSamplingLoadables\ListSamplingLoadablesCriteria';

    $built = new $criteria(
        sort: $sort::fromInput('not-a-column'),
        direction: 'desc',
        search: '',
        createdAt: DateRange::fromInput('', ''),
        perPage: 10,
    );

    expect($built->toSort())->toBe(['column' => 'created_at', 'direction' => 'desc'])
        ->and($built->toFilters())->toBe(['search' => '', 'created_from' => null, 'created_to' => null]);
});

it('writes a list command whose every field is a raw string defaulting to empty', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemCommand')))
        ->toContain('namespace App\Application\Sampling\UseCases\ListSamplingItem;')
        ->toContain('final class ListSamplingItemCommand extends Data')
        ->toContain("public readonly string \$sort = '',")
        ->toContain("public readonly string \$direction = '',")
        ->toContain("public readonly string \$search = '',")
        ->toContain("public readonly string \$createdFrom = '',")
        ->toContain("public readonly string \$createdTo = '',")
        ->toContain("public readonly string \$perPage = '',")
        ->not->toContain('EnumCast')
        ->not->toContain('define the command payload here')
        ->not->toContain('{{');
});

it('writes a list result carrying the rows, the sort and the filters', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemResult')))
        ->toContain('use Illuminate\Pagination\LengthAwarePaginator;')
        ->toContain('final class ListSamplingItemResult extends Data')
        ->toContain('@param  LengthAwarePaginator<int, SamplingItemListRow>  $samplingItems')
        ->toContain('public readonly LengthAwarePaginator $samplingItems,')
        ->toContain('public readonly array $sort,')
        ->toContain('public readonly array $filters,')
        ->not->toContain('EnumCast')
        ->not->toContain('define the result payload here')
        ->not->toContain('{{');
});

it('names the rows after the plural subject of the list', function () {
    runMakeUseCase(['name' => 'ListSamplingItems', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    expect(File::get(useCaseClassPath('ListSamplingItems/ListSamplingItemsResult')))
        ->toContain('public readonly LengthAwarePaginator $samplingItems,')
        ->and(File::get(useCaseClassPath('ListSamplingItems/ListSamplingItemsHandler')))
        ->toContain('samplingItems: $this->query->paginate($criteria),');
});

it('writes a list handler that settles the command into the criteria and returns the result', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemHandler')))
        ->toContain('use App\Application\Concerns\DateRange;')
        ->toContain('use App\Application\Concerns\PageSize;')
        ->toContain('use App\Application\Sampling\SamplingItemListSort;')
        ->toContain('$criteria = new ListSamplingItemCriteria(')
        ->toContain('sort: SamplingItemListSort::fromInput($command->sort),')
        ->toContain("direction: \$command->direction === 'asc' ? 'asc' : 'desc',")
        ->toContain('search: trim($command->search),')
        ->toContain('createdAt: DateRange::fromInput($command->createdFrom, $command->createdTo),')
        ->toContain('perPage: PageSize::fromInput($command->perPage)->value,')
        ->toContain('return new ListSamplingItemResult(')
        ->toContain('samplingItems: $this->query->paginate($criteria),')
        ->toContain('sort: $criteria->toSort(),')
        ->toContain('filters: $criteria->toFilters(),')
        ->not->toContain('implement the use case here')
        ->not->toContain('{{');
});

it('generates a list command, handler and result that run together as written', function () {
    runMakeUseCase(['name' => 'ListSamplingParcels', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    $namespace = 'App\Application\Sampling\UseCases\ListSamplingParcels';
    $handler = $namespace.'\ListSamplingParcelsHandler';
    $command = $namespace.'\ListSamplingParcelsCommand';

    $settled = null;
    $query = Mockery::mock($namespace.'\ListSamplingParcelsQuery');
    $query->shouldReceive('paginate')->once()->andReturnUsing(function ($criteria) use (&$settled) {
        $settled = $criteria;

        return new LengthAwarePaginator([], 0, $criteria->perPage);
    });

    $result = (new $handler($query))(new $command(
        sort: 'not-a-column',
        direction: 'sideways',
        search: '  crate  ',
        createdFrom: '2026-02-10',
        createdTo: 'not-a-day',
        perPage: '25',
    ));

    expect($settled->search)->toBe('crate')
        ->and($settled->perPage)->toBe(25)
        ->and($result->samplingParcels)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($result->sort)->toBe(['column' => 'created_at', 'direction' => 'desc'])
        ->and($result->filters)->toBe(['search' => 'crate', 'created_from' => '2026-02-10', 'created_to' => null]);

    $empty = new $command;

    expect([$empty->sort, $empty->direction, $empty->search, $empty->createdFrom, $empty->createdTo, $empty->perPage])
        ->each->toBe('');
});

it('creates the eloquent adapter under the queries folder, never under repositories', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(queryAdapterPath('EloquentListSamplingItemQuery')))
        ->toContain('namespace App\Infra\Persistence\Eloquent\Queries;')
        ->toContain('use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemQuery;')
        ->toContain('use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemCriteria;')
        ->toContain('use App\Application\Sampling\UseCases\ListSamplingItem\SamplingItemListRow;')
        ->toContain('class EloquentListSamplingItemQuery extends EloquentListQuery implements ListSamplingItemQuery')
        ->toContain('public function paginate(ListSamplingItemCriteria $criteria): LengthAwarePaginator')
        ->toContain('return $this->paginateRows(')
        ->not->toContain('makePaginator')
        ->not->toContain('{{');

    expect(File::exists(app_path('Infra/Persistence/Eloquent/Repositories/EloquentListSamplingItemQuery.php')))
        ->toBeFalse();
});

it('injects the port into the handler without importing it', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemHandler')))
        ->toContain('protected ListSamplingItemQuery $query,')
        ->not->toContain('use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemQuery;');
});

it('writes a command and a result whenever a query is asked for, since a list takes both', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->doesntExpectOutputToContain('What does this use case carry?')
        ->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemHandler')))
        ->toContain('public function __invoke(ListSamplingItemCommand $command): ListSamplingItemResult');

    expect(File::exists(useCaseClassPath('ListSamplingItem/ListSamplingItemCommand')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ListSamplingItem/ListSamplingItemResult')))->toBeTrue()
        ->and(File::exists(useCaseClassPath('ListSamplingItemHandler')))->toBeFalse();
});

it('refuses a repository on a list use case, which reads through its query port only', function () {
    runMakeUseCase([
        'name' => 'ListSamplingItem',
        '--domain' => 'Sampling',
        '--repo' => 'Sample',
        '--query' => true,
    ], carries: null)
        ->expectsOutputToContain('A list reads through its query port and never through a repository')
        ->assertFailed();

    expect(File::exists(useCaseClassPath('ListSamplingItem/ListSamplingItemHandler')))->toBeFalse();
});

it('creates the adapter test mirroring where the adapter lands', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    expect(File::get(queryAdapterTestPath('EloquentListSamplingItemQuery')))
        ->toContain("require_once __DIR__.'/../ListQueryContract.php';")
        ->toContain('listQueryContract(')
        ->toContain('query: ListSamplingItemQuery::class')
        ->toContain('use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemCriteria;')
        ->not->toContain('{{');
});

it('writes the adapter of a list in full, reading through the model it is named after', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    $adapter = queryAdapterPath('EloquentListSamplingItemQuery');

    expect(File::get($adapter))
        ->toContain('use App\Models\SamplingItem;')
        ->toContain('use App\Application\Sampling\SamplingItemListSort;')
        ->toContain('use Illuminate\Database\Eloquent\Builder;')
        ->toContain('$query = SamplingItem::query()')
        ->toContain('->tap(fn (Builder $query) => $this->applySearch($query, $criteria->search, self::SEARCHABLE_COLUMNS))')
        ->toContain("'sampling_items.created_at',")
        ->toContain('->orderBy($this->sortColumn($criteria->sort), $criteria->direction);')
        ->toContain('return $this->paginateRows($query, $criteria->perPage, fn (SamplingItem $samplingItem): SamplingItemListRow => $this->toRow($samplingItem));')
        ->toContain('private function sortColumn(SamplingItemListSort $sort): string')
        ->toContain("SamplingItemListSort::CreatedAt => 'sampling_items.created_at',")
        ->toContain('private function toRow(SamplingItem $samplingItem): SamplingItemListRow')
        ->toContain('id: $samplingItem->id,')
        ->not->toContain('RuntimeException')
        ->not->toContain('{{');

    // the list-queries `shape` rule reads the code without its comments
    expect(codeWithoutComments($adapter))
        ->toContain('$this->paginateRows(')
        ->not->toMatch('#->paginate\(#')
        ->not->toMatch('#\b(I?LIKE)\b#')
        ->not->toMatch('#/\*\*\s*@var\b#');
});

it('names the columns of the table a manifest designs for the model in the adapter\'s todos', function () {
    (new StructureFiles(base_path()))->write([
        'context' => 'SamplingLedgers',
        'aggregates' => [],
        'services' => [],
        'applicationServices' => [],
        'ports' => [],
        'useCases' => [],
        'enums' => [],
        'valueObjects' => [],
        'exceptions' => [],
        'entities' => [],
        'tables' => [
            'sampling_ledger_books' => [
                'model' => 'SamplingLedger',
                'columns' => [
                    'title' => ['type' => 'string', 'length' => 120],
                    'grade' => ['type' => 'string', 'length' => 20, 'enum' => 'LedgerGrade'],
                    'memo' => ['type' => 'text'],
                    'total_amount' => ['type' => 'unsignedBigInteger'],
                ],
                'foreignKeys' => [],
                'indexes' => [],
                'timestamps' => true,
                'softDeletes' => false,
            ],
        ],
    ]);

    runMakeUseCase(['name' => 'ListSamplingLedgers', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->assertSuccessful();

    expect(File::get(queryAdapterPath('EloquentListSamplingLedgersQuery')))
        ->toContain(<<<'PHP'
                private const SEARCHABLE_COLUMNS = [
                    // 'sampling_ledger_books.title',
                    // 'sampling_ledger_books.memo',
                ];
            PHP)
        ->toContain("// ->when(\$criteria->grade !== null, fn (Builder \$query) => \$query->where('sampling_ledger_books.grade', \$criteria->grade))")
        ->toContain("SamplingLedgerListSort::CreatedAt => 'sampling_ledger_books.created_at',")
        ->toContain(<<<'PHP'
                    return new SamplingLedgerListRow(
                        id: $samplingLedger->id,
                        // title: $samplingLedger->title,
                        // grade: $samplingLedger->grade,
                        // memo: $samplingLedger->memo,
                        // totalAmount: $samplingLedger->total_amount,
                    );
            PHP);
});

it('writes the adapter test with every hook of the contract filled in', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    expect(File::get(queryAdapterTestPath('EloquentListSamplingItemQuery')))
        ->toContain(<<<'PHP'
use App\Application\Concerns\DateRange;
use App\Application\Sampling\SamplingItemListSort;
use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemCriteria;
use App\Application\Sampling\UseCases\ListSamplingItem\ListSamplingItemQuery;
use App\Infra\Persistence\Eloquent\Queries\EloquentListSamplingItemQuery;
use App\Models\SamplingItem;
PHP)
        ->toContain(<<<'PHP'
    criteria: fn (array $overrides): ListSamplingItemCriteria => new ListSamplingItemCriteria(
        sort: SamplingItemListSort::CreatedAt,
        direction: 'desc',
        search: $overrides['search'] ?? '',
        createdAt: DateRange::fromInput('', ''),
        perPage: $overrides['perPage'] ?? 10,
    ),
    seed: fn (int $count) => SamplingItem::factory()->count($count)->create(),
    break: fn () => breakListQueryColumn('sampling_items', 'created_at'),
PHP)
        ->toContain("describe('EloquentListSamplingItemQuery', function () {")
        ->toContain('expect(app(ListSamplingItemQuery::class))->toBeInstanceOf(EloquentListSamplingItemQuery::class);')
        ->not->toContain('LogicException')
        ->not->toContain('{{');
});

it('writes an adapter and a test that pint leaves as they are', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    $pint = Process::path(base_path())->run([
        base_path('vendor/bin/pint'),
        '--test',
        queryAdapterPath('EloquentListSamplingItemQuery'),
        queryAdapterTestPath('EloquentListSamplingItemQuery'),
    ]);

    expect($pint->successful())->toBeTrue($pint->output());
});

/**
 * A model whose table is not the one Laravel would guess, keyed by a string like every
 * model the kit's lists read.
 */
function writeSamplingBinModel(): void
{
    File::put(app_path('Models/SamplingBin.php'), <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SamplingBin extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'sample_bins';

    protected $guarded = [];
}
PHP);
}

it('qualifies the columns with the table the model already declares', function () {
    writeSamplingBinModel();

    runMakeUseCase(['name' => 'ListSamplingBins', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->doesntExpectOutputToContain('does not exist yet')
        ->assertSuccessful();

    expect(File::get(queryAdapterPath('EloquentListSamplingBinsQuery')))
        ->toContain("SamplingBinListSort::CreatedAt => 'sample_bins.created_at',")
        ->and(File::get(queryAdapterTestPath('EloquentListSamplingBinsQuery')))
        ->toContain("breakListQueryColumn('sample_bins', 'created_at')");
});

it('generates a list that reads, pages, searches and filters the database as written', function () {
    writeSamplingBinModel();
    runMakeUseCase(['name' => 'ListSamplingBins', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    // A project names its searchable columns; the generated adapter leaves the list empty.
    $adapterPath = queryAdapterPath('EloquentListSamplingBinsQuery');
    File::put($adapterPath, str_replace("// 'sample_bins.name',", "'sample_bins.name',", File::get($adapterPath)));

    Schema::create('sample_bins', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    DB::table('sample_bins')->insert([
        ['id' => 'bin-1', 'name' => 'red bin', 'created_at' => '2026-03-01 09:00:00', 'updated_at' => '2026-03-01 09:00:00'],
        ['id' => 'bin-2', 'name' => 'blue bin', 'created_at' => '2026-03-02 09:00:00', 'updated_at' => '2026-03-02 09:00:00'],
        ['id' => 'bin-3', 'name' => 'green bin', 'created_at' => '2026-03-03 09:00:00', 'updated_at' => '2026-03-03 09:00:00'],
    ]);

    $namespace = 'App\Application\Sampling\UseCases\ListSamplingBins';
    $command = $namespace.'\ListSamplingBinsCommand';
    $handler = new ($namespace.'\ListSamplingBinsHandler')(new ('App\Infra\Persistence\Eloquent\Queries\EloquentListSamplingBinsQuery'));
    $ids = fn ($result): array => array_map(fn ($row) => $row->toArray()['id'], $result->samplingBins->items());

    $everything = $handler(new $command);

    expect($everything->samplingBins->total())->toBe(3)
        ->and($everything->samplingBins->items())->each->toBeInstanceOf($namespace.'\SamplingBinListRow')
        ->and($ids($everything))->toBe(['bin-3', 'bin-2', 'bin-1'])
        ->and($ids($handler(new $command(direction: 'asc'))))->toBe(['bin-1', 'bin-2', 'bin-3'])
        ->and($ids($handler(new $command(search: 'blue'))))->toBe(['bin-2'])
        ->and($ids($handler(new $command(createdFrom: '2026-03-02', createdTo: '2026-03-02'))))->toBe(['bin-2'])
        ->and($handler(new $command(search: 'blue'))->filters)->toBe(['search' => 'blue', 'created_from' => null, 'created_to' => null]);
});

it('warns when the model the adapter reads through does not exist yet', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->expectsOutputToContain('Model [App\Models\SamplingItem] does not exist yet — EloquentListSamplingItemQuery reads through it.')
        ->assertSuccessful();
});

it('keeps the commented outline for a read port that names no model', function () {
    runMakeUseCase(['name' => 'ReadSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->doesntExpectOutputToContain('Model [')
        ->assertSuccessful();

    expect(File::get(queryAdapterPath('EloquentReadSamplingItemQuery')))
        ->toContain("throw new RuntimeException('EloquentReadSamplingItemQuery::paginate() is not implemented yet.');")
        ->not->toContain('App\Models')
        ->not->toContain('{{')
        ->and(File::get(queryAdapterTestPath('EloquentReadSamplingItemQuery')))
        ->toContain('LogicException')
        ->not->toContain('{{');
});

it('spells out the binding the generated adapter still needs', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)
        ->expectsOutputToContain('ListSamplingItemQuery::class => EloquentListSamplingItemQuery::class')
        ->assertSuccessful();
});

it('says nothing about a binding when no query was asked for', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])
        ->doesntExpectOutputToContain('PersistenceServiceProvider')
        ->assertSuccessful();
});

it('leaves a hand written port and adapter untouched', function () {
    runMakeUseCase(['name' => 'ListSamplingItem', '--domain' => 'Sampling', '--query' => true], carries: null)->run();

    File::put(useCaseClassPath('ListSamplingItem/ListSamplingItemQuery'), '<?php // hand written port');
    File::put(queryAdapterPath('EloquentListSamplingItemQuery'), '<?php // hand written adapter');

    runMakeUseCase([
        'name' => 'ListSamplingItem',
        '--domain' => 'Sampling',
        '--query' => true,
        '--force' => true,
    ], carries: null)->assertSuccessful();

    expect(File::get(useCaseClassPath('ListSamplingItem/ListSamplingItemQuery')))->toBe('<?php // hand written port')
        ->and(File::get(queryAdapterPath('EloquentListSamplingItemQuery')))->toBe('<?php // hand written adapter');
});

it('creates no query classes unless asked to', function () {
    runMakeUseCase(['name' => 'ArchiveSamplingItem', '--domain' => 'Sampling'])->run();

    expect(File::exists(useCaseClassPath('ArchiveSamplingItemQuery')))->toBeFalse()
        ->and(File::exists(queryAdapterPath('EloquentArchiveSamplingItemQuery')))->toBeFalse();
});

describe('--field', function () {
    beforeEach(function () {
        File::ensureDirectoryExists(app_path('Domain/SamplingFieldsDomain/Box/Enums'));
        File::put(app_path('Domain/SamplingFieldsDomain/Box/Enums/SamplingFieldGrade.php'), "<?php\n\nnamespace App\\Domain\\SamplingFieldsDomain\\Box\\Enums;\n\nenum SamplingFieldGrade: string\n{\n    case Top = 'top';\n}\n");
    });

    afterEach(function () {
        File::deleteDirectory(app_path('Domain/SamplingFieldsDomain'));
        File::delete([queryAdapterPath('EloquentListSamplingFieldBoxesQuery'), queryAdapterTestPath('EloquentListSamplingFieldBoxesQuery')]);
        File::delete(app_path('Application/Sampling/SamplingFieldBoxListSort.php'));
    });

    it('writes the Command\'s fields in order, an enum cast from its value, and imports what they name', function () {
        runMakeUseCase([
            'name' => 'FileSamplingFieldBox',
            '--domain' => 'Sampling',
            '--command' => true,
            '--field' => ['name:string', 'grade:?SamplingFieldsDomain/Box/SamplingFieldGrade', 'price:Shared/Money'],
        ], carries: null)->assertSuccessful();

        expect(File::get(useCaseClassPath('FileSamplingFieldBox/FileSamplingFieldBoxCommand')))->toBe(<<<'PHP'
<?php

namespace App\Application\Sampling\UseCases\FileSamplingFieldBox;

use App\Domain\SamplingFieldsDomain\Box\Enums\SamplingFieldGrade;
use App\Domain\Shared\ValueObjects\Money;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

final class FileSamplingFieldBoxCommand extends Data
{
    public function __construct(
        public readonly string $name,
        #[WithCast(EnumCast::class)]
        public readonly ?SamplingFieldGrade $grade,
        public readonly Money $price,
    ) {}
}

PHP);
    });

    it('writes fields the structure reader reads back as the manifest wrote them', function () {
        $fields = ['name' => 'string', 'grade' => '?SamplingFieldsDomain/Box/SamplingFieldGrade', 'price' => 'Shared/Money'];

        runMakeUseCase([
            'name' => 'FileSamplingFieldBox',
            '--domain' => 'Sampling',
            '--command' => true,
            '--field' => array_map(fn (string $name, string $type): string => "{$name}:{$type}", array_keys($fields), $fields),
        ], carries: null)->assertSuccessful();

        expect((new StructureReader(base_path()))->read('Sampling')['useCases']['FileSamplingFieldBox']['fields'])->toBe($fields);
    });

    it('writes a list\'s filters as raw strings beside the properties every List Command carries', function () {
        runMakeUseCase([
            'name' => 'ListSamplingFieldBoxes',
            '--domain' => 'Sampling',
            '--query' => true,
            '--field' => ['grade:string', 'colour:string'],
        ], carries: null)->assertSuccessful();

        expect(File::get(useCaseClassPath('ListSamplingFieldBoxes/ListSamplingFieldBoxesCommand')))
            ->toContain("        public readonly string \$search = '',\n        public readonly string \$grade = '',\n        public readonly string \$colour = '',\n        public readonly string \$createdFrom = '',")
            ->not->toContain('one raw string per filter');
    });

    it('keeps the outline of a Command given no fields', function () {
        runMakeUseCase(['name' => 'FileSamplingFieldBox', '--domain' => 'Sampling', '--command' => true], carries: null)->assertSuccessful();

        expect(File::get(useCaseClassPath('FileSamplingFieldBox/FileSamplingFieldBoxCommand')))
            ->toContain("use Spatie\\LaravelData\\Attributes\\WithCast;\nuse Spatie\\LaravelData\\Casts\\EnumCast;\nuse Spatie\\LaravelData\\Data;")
            ->toContain("        // define the command payload here, e.g.\n        // public readonly string \$name,\n        // #[WithCast(EnumCast::class)]\n        // public readonly CountryCode \$countryCode,\n    ) {}");
    });

    it('refuses fields on a use case with no Command, a list filter that is not a string or one every List Command has, and a type that names nothing built', function (array $arguments, string $error) {
        runMakeUseCase(['name' => 'FileSamplingFieldBox', '--domain' => 'Sampling', ...$arguments], carries: null)
            ->expectsOutputToContain($error)
            ->assertFailed();

        expect(File::exists(useCaseClassPath('FileSamplingFieldBox/FileSamplingFieldBoxHandler')))->toBeFalse()
            ->and(File::exists(useCaseClassPath('FileSamplingFieldBoxHandler')))->toBeFalse();
    })->with([
        'plain' => [['--plain' => true, '--field' => ['name:string']], 'Only a use case that takes a Command has fields.'],
        'list filter type' => [['name' => 'ListSamplingFieldBoxes', '--query' => true, '--field' => ['grade:int']], 'The filter grade arrives as a raw string'],
        'list default' => [['name' => 'ListSamplingFieldBoxes', '--query' => true, '--field' => ['search:string']], 'Every List Command already carries search'],
        'unbuilt type' => [['--command' => true, '--field' => ['grade:SamplingFieldsDomain/Box/SamplingFieldShade']], 'names no class yet'],
        'not name:Type' => [['--command' => true, '--field' => ['Grade']], 'is not name:Type'],
    ]);
});
