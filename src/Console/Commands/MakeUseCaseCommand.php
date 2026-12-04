<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\GeneratorCommand;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Override;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\ResolvesDomain;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\ResolvesManifestTypes;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\WritesClassesFromStubs;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\WritesCrudHandlers;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\WritesDesignedLists;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureFiles;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureReader;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureTableWriter;
use Playerarm123\LaravelWorkflowKit\WorkflowKit;

use function Laravel\Prompts\select;

#[Signature('make:use-case {name : The use case name, without the Handler suffix} {--domain= : Domain that owns the use case, e.g. LotteryDefinition} {--repo= : Domain repository injected into the handler} {--c|command : Also create the command class} {--r|result : Also create the result class; needs --command} {--query : Also create the read query port and its Eloquent adapter; implies --command --result} {--plain : Create the handler without a command or a result} {--reads= : Also create the read class a plain handler hands back, at the root of its context, such as UserDetails} {--creates : Inject the IdGenerator; the handler mints the id of the root it creates} {--field=* : A field of the Command as name:Type, in order, typed as the structure manifest writes it; a list\'s filters are strings} {--crud= : For a CRUD aggregate: create, update or delete, to write the whole handler and its test} {--audit=* : With --crud, a property the audit entry records, as name:Type} {--create-field=* : With --crud, a parameter of the root\'s create(), as name:Type, which the test builds a root with} {--model= : With --query, the model the list reads through, when it is not the one the use case names} {--row=* : With --query, a key of the list\'s Row as name:Type, in order from id:string, read from the designed table} {--searchable=* : With --row, a text column of the designed table the search runs across} {--sortable=* : With --row, a key the list sorts by besides created_at, in snake_case} {--filter=* : With --row, the backed enum a filter of the Command settles into, as name:Context/Aggregate/Name} {--force : Overwrite the handler if it already exists}')]
#[Description('Create a new application use case handler')]
class MakeUseCaseCommand extends GeneratorCommand implements PromptsForMissingInput
{
    use ResolvesDomain;
    use ResolvesManifestTypes;
    use WritesClassesFromStubs;
    use WritesCrudHandlers;
    use WritesDesignedLists;

    protected $type = 'Use case handler';

    /**
     * Whether the use case carries a command and a result.
     *
     * @var array{command: bool, result: bool}|null
     */
    protected ?array $payloads = null;

    /**
     * The table a manifest designs for the list's model, once read: `false` while unread.
     *
     * @var array<string, mixed>|false|null
     */
    protected array|false|null $designedListTable = false;

    /**
     * The Command's fields from `--field`, in order: each one's name, the type it is declared with,
     * the classes it names, and whether that type is an enum.
     *
     * @var list<array{name: string, code: string, classes: list<string>, enum: bool}>
     */
    protected array $commandFields = [];

    /**
     * The classes the Command's fields name from outside its namespace, by the name the code uses.
     *
     * @var array<string, string>
     */
    protected array $commandImports = [];

    #[Override]
    public function handle(): int
    {
        $this->forgetResolvedDomain();
        $this->payloads = null;
        $this->designedListTable = false;

        if ($this->resolveDomain() === null) {
            $this->reportMissingDomain();

            return self::FAILURE;
        }

        if ($this->carriesQuery() && filled($this->option('repo'))) {
            $this->components->error('A list reads through its query port and never through a repository, so it writes nothing and records no audit entry (list-queries.md). Drop --repo.');

            return self::FAILURE;
        }

        if ($this->option('result') && ! $this->option('command') && ! $this->carriesQuery()) {
            $this->components->error('A Result comes back only from a Command (handlers.md). Pass --command --result.');

            return self::FAILURE;
        }

        if ($this->resolvePayloads() === null) {
            $this->components->error('Could not tell what this use case carries. Pass --command, --command --result, or --plain.');

            return self::FAILURE;
        }

        if ($this->readName() !== null && ($this->carriesCommand() || $this->carriesResult())) {
            $this->components->error('Only a plain handler hands back a read class. A use case with a Command returns its Result, an id or nothing (handlers.md). Drop --reads or pass --plain.');

            return self::FAILURE;
        }

        $fieldProblem = $this->readCommandFields() ?? $this->readCrudOptions() ?? $this->readListOptions();

        if ($fieldProblem !== null) {
            $this->components->error($fieldProblem);

            return self::FAILURE;
        }

        if (parent::handle() === false) {
            return self::FAILURE;
        }

        $this->createPayloads();

        $this->createRead();

        $this->createQuery();

        $this->createTest();

        $this->warnAboutCollaborators();

        return self::SUCCESS;
    }

    #[Override]
    protected function getStub()
    {
        return WorkflowKit::stubPath('use-case-handler.stub');
    }

    #[Override]
    protected function getDefaultNamespace($rootNamespace)
    {
        return $rootNamespace.'\Application\\'.$this->resolveDomain().'\UseCases'.$this->ownFolderNamespace();
    }

    #[Override]
    protected function getNameInput()
    {
        return $this->useCaseName().'Handler';
    }

    #[Override]
    protected function buildClass($name)
    {
        return str_replace(
            array_keys($this->stubReplacements()),
            array_values($this->stubReplacements()),
            parent::buildClass($name),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function stubReplacements(): array
    {
        return [
            '{{ useStatements }}' => $this->useStatements(),
            '{{ constructor }}' => $this->constructor(),
            '{{ invokeParameters }}' => $this->carriesCommand() ? $this->commandName().' $command' : ($this->crud() === 'delete' ? 'string $id' : ''),
            '{{ returnType }}' => $this->returnType(),
            '{{ handlerBody }}' => $this->handlerBody(),
            '{{ commandImports }}' => $this->commandImportLines(),
            '{{ commandFields }}' => $this->commandFieldLines(),
            '{{ listFilters }}' => $this->listFilterLines(),
            '{{ query }}' => $this->queryName(),
            '{{ namespacedQuery }}' => $this->namespacedQuery(),
            '{{ criteria }}' => $this->criteriaName(),
            '{{ namespacedCriteria }}' => $this->namespacedCriteria(),
            '{{ adapter }}' => $this->adapterName(),
            '{{ namespacedAdapter }}' => $this->namespacedAdapter(),
            '{{ rowType }}' => $this->rowTypeName(),
            '{{ namespacedRow }}' => $this->namespacedRow(),
            '{{ sort }}' => $this->sortName(),
            '{{ namespacedSort }}' => $this->namespacedSort(),
            '{{ rows }}' => $this->rowsName(),
            '{{ model }}' => (string) $this->listModel(),
            '{{ namespacedModel }}' => (string) $this->namespacedModel(),
            '{{ modelVariable }}' => Str::camel((string) $this->listModel()),
            '{{ searchableColumns }}' => $this->searchableColumns(),
            '{{ filterColumn }}' => $this->filterColumn(),
            '{{ filterProperty }}' => Str::camel($this->filterColumn()),
            '{{ rowColumns }}' => $this->rowColumns(),
            '{{ table }}' => (string) $this->tableName(),
            ...$this->designedListReplacements(),
        ];
    }

    /**
     * The table a context manifest designs for the list's model (structure.md, "Tables"), whose
     * columns the adapter's todos name, or null when none does.
     *
     * @return array<string, mixed>|null
     */
    protected function designedListTable(): ?array
    {
        if ($this->designedListTable !== false) {
            return $this->designedListTable;
        }

        $subject = $this->listModel();
        $this->designedListTable = null;

        foreach ($subject === null ? [] : (new StructureFiles(base_path()))->designedTables() as $name => $designed) {
            if (($designed['table']['model'] ?? null) === $subject) {
                return $this->designedListTable = ['name' => $name, ...$designed['table']];
            }
        }

        return null;
    }

    /**
     * The designed table's columns by name, with their definitions.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function designedListColumns(): array
    {
        $columns = $this->designedListTable()['columns'] ?? [];

        return is_array($columns) ? array_filter($columns, is_array(...)) : [];
    }

    /**
     * A commented entry of SEARCHABLE_COLUMNS per text column the designed table holds, for a
     * person to keep the ones the search runs across.
     */
    protected function searchableColumns(): string
    {
        $designed = $this->designedSearchableColumns();

        if ($designed !== null) {
            return $designed;
        }

        $table = (string) $this->tableName();
        $texts = array_keys(array_filter(
            $this->designedListColumns(),
            fn (array $column): bool => ! isset($column['enum']) && in_array($column['type'] ?? null, ['string', 'char', ...StructureTableWriter::TEXTS], true),
        ));

        return implode("\n", array_map(fn (string $column): string => "        // '{$table}.{$column}',", $texts === [] ? ['name'] : $texts));
    }

    /**
     * The column the commented filter names: the designed table's first enum column, else `status`.
     */
    protected function filterColumn(): string
    {
        foreach ($this->designedListColumns() as $column => $definition) {
            if (isset($definition['enum'])) {
                return (string) $column;
            }
        }

        return 'status';
    }

    /**
     * A commented argument of the Row per column the designed table holds, for a person to keep
     * the ones the Row carries.
     */
    protected function rowColumns(): string
    {
        $designed = $this->designedRowColumns();

        if ($designed !== null) {
            return $designed;
        }

        $variable = Str::camel((string) $this->listModel());

        return implode('', array_map(
            fn (string $column): string => '            // '.Str::camel($column).": \${$variable}->{$column},\n",
            array_map(strval(...), array_keys($this->designedListColumns())),
        ));
    }

    /**
     * A handler that creates a root hands its new id back, unless a Result carries it.
     */
    protected function returnType(): string
    {
        return match (true) {
            $this->carriesResult() => $this->resultName(),
            $this->readName() !== null => $this->readName(),
            $this->creates() => 'string',
            default => 'void',
        };
    }

    protected function handlerBody(): string
    {
        if ($this->carriesQuery()) {
            return $this->listHandlerBody();
        }

        if ($this->crud() !== null) {
            return $this->crudHandlerBody();
        }

        if ($this->writes()) {
            return $this->writingHandlerBody();
        }

        if ($this->readName() !== null) {
            return "        // read it through an application port of the context and hand back a {$this->readName()}";
        }

        if (! $this->creates()) {
            return '        // implement the use case here';
        }

        $body = "        \$id = \$this->ids->next();\n\n        // build the aggregate with \$id and save it";

        return $this->carriesResult() ? $body : $body."\n\n        return \$id;";
    }

    /**
     * A handler that writes records what it changed, in the same transaction (audit-log.md).
     * The record() call is left commented until the aggregate exists, so the audit-log check
     * keeps naming the handler until someone writes it. The transaction call is split in two
     * so handlers.md's check, which reads every entry point's code, does not take this
     * generator for an entry point that opens one.
     */
    protected function writingHandlerBody(): string
    {
        $event = $this->auditSubject().'.'.($this->creates() ? 'created' : 'changed');
        $returnsId = $this->creates() && ! $this->carriesResult();
        $mint = $this->creates() ? "        \$id = \$this->ids->next();\n\n" : '';
        $uses = $this->creates() ? ' use ($id)' : '';
        $steps = $this->creates()
            ? '// build the aggregate with $id and save it'
            : '// load the aggregate, change it through its own methods and update it';
        $return = $returnsId ? "\n\n            return \$id;" : '';

        return $mint
            .'        '.($returnsId ? 'return ' : '').'DB::transaction'."(function (){$uses} {\n"
            ."            {$steps}\n"
            ."            // \$this->audit->record('{$event}', \$aggregate); — name the verb in the past tense{$return}\n"
            .'        });';
    }

    /**
     * A list settles every raw value of its Command into the Criteria, each with a fallback
     * so a hand-edited url still gets a page, and hands back what it settled on
     * (list-queries.md). `desc` is the natural order of the default sort, newest first.
     */
    protected function listHandlerBody(): string
    {
        return '        $criteria = new '.$this->criteriaName()."(\n"
            .'            sort: '.$this->sortName()."::fromInput(\$command->sort),\n"
            ."            direction: \$command->direction === 'asc' ? 'asc' : 'desc',\n"
            ."            search: trim(\$command->search),\n"
            .($this->designedFilterSettling() ?? "            // one settled value per filter, null meaning \"do not filter\", e.g.\n"
                ."            // status: SampleStatus::tryFrom(\$command->status),\n")
            ."            createdAt: DateRange::fromInput(\$command->createdFrom, \$command->createdTo),\n"
            ."            perPage: PageSize::fromInput(\$command->perPage)->value,\n"
            ."        );\n\n"
            .'        return new '.$this->resultName()."(\n"
            .'            '.$this->rowsName().": \$this->query->paginate(\$criteria),\n"
            ."            sort: \$criteria->toSort(),\n"
            ."            filters: \$criteria->toFilters(),\n"
            .'        );';
    }

    /**
     * A handler writes when it is given a repository to write through.
     */
    protected function writes(): bool
    {
        return $this->repositoryName() !== null;
    }

    /**
     * `SampleItemRepository` records events about `sample_item`, the subject type the audit
     * adapter stores for `SampleItemEntity`.
     */
    protected function auditSubject(): string
    {
        return Str::snake((string) Str::of((string) $this->repositoryName())->chopEnd('Repository'));
    }

    /**
     * The import block of the handler, empty when it injects nothing from the domain.
     */
    protected function useStatements(): string
    {
        $imports = array_filter([
            $this->creates() ? $this->namespacedIdGenerator() : null,
            $this->namespacedRepository(),
            $this->namespacedRead(),
            $this->crud() === 'create' ? $this->namespacedCrudEntity() : null,
            $this->writes() ? $this->rootNamespace().'Application\\Audit\\AuditLog' : null,
            $this->writes() ? 'Illuminate\\Support\\Facades\\DB' : null,
            ...($this->carriesQuery() ? [
                $this->namespacedSort(),
                $this->rootNamespace().'Application\\Concerns\\DateRange',
                $this->rootNamespace().'Application\\Concerns\\PageSize',
                ...$this->designedFilterClasses(),
            ] : []),
        ]);
        sort($imports);

        return $imports === [] ? '' : "\n".implode('', array_map(fn (string $import) => 'use '.$import.";\n", $imports));
    }

    protected function creates(): bool
    {
        return (bool) $this->option('creates');
    }

    /**
     * The id port every handler mints new ids through (handlers.md).
     */
    protected function namespacedIdGenerator(): string
    {
        return $this->rootNamespace().'Domain\\Shared\\Ports\\IdGenerator';
    }

    /**
     * The constructor of the handler, empty when the handler depends on nothing.
     *
     * @return array<string, string> property name keyed by the type it is typed with
     */
    protected function dependencies(): array
    {
        $dependencies = [];

        if ($this->creates()) {
            $dependencies['ids'] = 'IdGenerator';
        }

        $repository = $this->repositoryName();

        if ($repository !== null) {
            $dependencies['repo'] = $repository;
            $dependencies['audit'] = 'AuditLog';
        }

        if ($this->carriesQuery()) {
            $dependencies['query'] = $this->queryName();
        }

        return $dependencies;
    }

    protected function constructor(): string
    {
        $dependencies = $this->dependencies();

        if ($dependencies === []) {
            return '';
        }

        $properties = '';

        foreach ($dependencies as $property => $type) {
            $properties .= "\n        protected ".$type.' $'.$property.',';
        }

        return "\n    public function __construct(".$properties."\n    ) {}\n";
    }

    /**
     * The use case base name, stripped of any Handler decoration.
     */
    protected function useCaseName(): string
    {
        return (string) Str::of($this->argument('name'))
            ->trim()
            ->replace('/', '\\')
            ->afterLast('\\')
            ->studly()
            ->chopEnd('Handler');
    }

    /**
     * The read class a plain handler hands back, such as `UserDetails`, or null when it hands
     * back nothing of its own.
     */
    protected function readName(): ?string
    {
        $read = $this->option('reads');

        if (blank($read)) {
            return null;
        }

        return (string) Str::of($read)->trim()->replace('/', '\\')->afterLast('\\')->studly();
    }

    /**
     * The read class sits at the root of its context, beside the application port that fills
     * it, the way the media feature keeps MediaFolderOption beside MediaFolderDirectory.
     */
    protected function namespacedRead(): ?string
    {
        $read = $this->readName();

        return $read === null ? null : $this->rootNamespace().'Application\\'.$this->resolveDomain().'\\'.$read;
    }

    protected function commandName(): string
    {
        return $this->useCaseName().'Command';
    }

    protected function resultName(): string
    {
        return $this->useCaseName().'Result';
    }

    protected function queryName(): string
    {
        return $this->useCaseName().'Query';
    }

    protected function adapterName(): string
    {
        return 'Eloquent'.$this->queryName();
    }

    protected function criteriaName(): string
    {
        return $this->useCaseName().'Criteria';
    }

    /**
     * `ListLotteryTypes` reads rows of `LotteryTypeListRow` — the name every list row carries
     * (list-queries.md). A use case that does not start with List keeps `{UseCase}Row`.
     */
    protected function rowTypeName(): string
    {
        return $this->listItemName().'Row';
    }

    /**
     * `ListLotteryTypes` sorts by `LotteryTypeListSort`, named like its row.
     */
    protected function sortName(): string
    {
        return $this->listItemName().'Sort';
    }

    /**
     * The singular subject of a List use case with `List` appended, or the use case itself.
     */
    protected function listItemName(): string
    {
        return StructureReader::listItemOf($this->useCaseName());
    }

    /**
     * `ListLotteryTypes` lists `LotteryType`, the model its adapter reads. A use case that
     * does not start with List names no model.
     */
    protected function listSubject(): ?string
    {
        $name = $this->useCaseName();

        return str_starts_with($name, 'List') && strlen($name) > 4
            ? Str::singular(substr($name, 4))
            : null;
    }

    /**
     * The model a list's adapter reads through: `--model`, else the one the use case names.
     */
    protected function listModel(): ?string
    {
        $model = $this->option('model');

        return $this->listSubject() === null ? null : (is_string($model) && $model !== '' ? Str::studly($model) : $this->listSubject());
    }

    protected function namespacedModel(): ?string
    {
        $subject = $this->listModel();

        return $subject === null ? null : $this->qualifyModel($subject);
    }

    /**
     * The table the adapter qualifies its columns with: the model's own when it exists, else the
     * one a context manifest designs for it, otherwise the one Laravel would give it.
     */
    protected function tableName(): ?string
    {
        $model = $this->namespacedModel();

        if ($model === null) {
            return null;
        }

        return match (true) {
            class_exists($model) && is_subclass_of($model, Model::class) => (new $model)->getTable(),
            $this->designedListTable() !== null => (string) $this->designedListTable()['name'],
            default => Str::snake(Str::pluralStudly((string) $this->listModel())),
        };
    }

    /**
     * A list names its model, so its adapter and that adapter's test are written out in full.
     * Any other read port keeps the commented outline.
     */
    protected function queryStub(string $stub): string
    {
        return $this->listSubject() === null ? $stub.'.no-model.stub' : $stub.'.stub';
    }

    /**
     * The Result property the rows travel in: `ListLotteryTypes` hands back `lotteryTypes`,
     * the name make:controller reads for the rows prop. A use case that does not start with
     * List hands back `rows`.
     */
    protected function rowsName(): string
    {
        $subject = $this->listSubject();

        return $subject === null ? 'rows' : Str::camel(Str::pluralStudly($subject));
    }

    /**
     * The port sits in the use case's own folder, so the handler never imports it.
     */
    protected function namespacedQuery(): string
    {
        return $this->qualifyClass($this->queryName());
    }

    protected function namespacedCriteria(): string
    {
        return $this->qualifyClass($this->criteriaName());
    }

    protected function namespacedRow(): string
    {
        return $this->qualifyClass($this->rowTypeName());
    }

    /**
     * The sort enum sits at the context level, where every list's enum already lives —
     * a controller or a second use case reads the same one.
     */
    protected function namespacedSort(): string
    {
        return $this->rootNamespace().'Application\\'.$this->resolveDomain().'\\'.$this->sortName();
    }

    /**
     * The adapter lives with the other read queries, never in Repositories/ — the classes
     * there all extend EloquentRepository, which a read query is not.
     */
    protected function namespacedAdapter(): string
    {
        return $this->rootNamespace().'Infra\\Persistence\\Eloquent\\Queries\\'.$this->adapterName();
    }

    /**
     * The payload classes the use case carries, asked for when no flag settles it.
     *
     * @return array{command: bool, result: bool}|null
     */
    protected function resolvePayloads(): ?array
    {
        if ($this->payloads !== null) {
            return $this->payloads;
        }

        if ($this->carriesQuery()) {
            return $this->payloads = ['command' => true, 'result' => true];
        }

        if ($this->option('command')) {
            return $this->payloads = [
                'command' => true,
                'result' => (bool) $this->option('result'),
            ];
        }

        if ($this->option('plain')) {
            return $this->payloads = ['command' => false, 'result' => false];
        }

        if (! $this->input->isInteractive()) {
            return null;
        }

        $carries = select(
            label: 'What does this use case carry?',
            options: [
                'none' => 'Nothing, the handler stands alone',
                'command' => 'A command',
                'both' => 'A command and a result',
            ],
        );

        return $this->payloads = [
            'command' => in_array($carries, ['command', 'both'], true),
            'result' => $carries === 'both',
        ];
    }

    protected function domainSubject(): string
    {
        return 'use case';
    }

    protected function carriesCommand(): bool
    {
        return $this->payloads['command'] ?? false;
    }

    protected function carriesResult(): bool
    {
        return $this->payloads['result'] ?? false;
    }

    protected function carriesQuery(): bool
    {
        return (bool) $this->option('query');
    }

    /**
     * A use case carrying a command, a result or a read port gets a folder of its own —
     * the port has to land beside the handler for the handler to reach it unimported.
     */
    protected function hasOwnFolder(): bool
    {
        return $this->carriesCommand() || $this->carriesResult() || $this->carriesQuery();
    }

    protected function ownFolderNamespace(): string
    {
        return $this->hasOwnFolder() ? '\\'.$this->useCaseName() : '';
    }

    protected function repositoryName(): ?string
    {
        $repository = $this->option('repo');

        if (blank($repository)) {
            return null;
        }

        return (string) Str::of($repository)
            ->trim()
            ->replace('/', '\\')
            ->afterLast('\\')
            ->studly()
            ->chopEnd('Repository')
            ->append('Repository');
    }

    /**
     * A use case names its context, but a repository lives inside an aggregate, so the
     * aggregate folder is taken from the repository itself: LotteryTypeRepository sits
     * in Domain\{Context}\LotteryType.
     */
    protected function namespacedRepository(): ?string
    {
        $repository = $this->repositoryName();

        if ($repository === null) {
            return null;
        }

        $aggregate = Str::of($repository)->chopEnd('Repository');

        return $this->rootNamespace().'Domain\\'.$this->resolveDomain().'\\'.$aggregate.'\\'.$repository;
    }

    /**
     * Reads each `--field` into the Command's code, or says what is wrong with one. A type is
     * written as the structure manifest writes a use case's (structure.md): a builtin,
     * `Shared/Name`, `Context/Aggregate/Name`, or any other class by its full name. A list's
     * filters arrive as raw strings beside the properties every List Command carries.
     */
    protected function readCommandFields(): ?string
    {
        $this->commandFields = [];
        $this->commandImports = [];
        $given = array_values(array_map(strval(...), (array) $this->option('field')));

        if ($given === []) {
            return null;
        }

        if (! $this->carriesCommand()) {
            return 'Only a use case that takes a Command has fields. Drop --field, or pass --command.';
        }

        $namespace = $this->getNamespace($this->qualifyClass($this->commandName()));

        foreach ($given as $field) {
            [$name, $type] = array_map(trim(...), explode(':', $field, 2) + [1 => '']);

            if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1 || $type === '') {
                return "The field {$field} is not name:Type with a camelCase name.";
            }

            if (in_array($name, array_column($this->commandFields, 'name'), true)) {
                return "The field {$name} is given twice.";
            }

            if ($this->carriesQuery()) {
                if (in_array($name, StructureFiles::LIST_COMMAND_DEFAULTS, true)) {
                    return "Every List Command already carries {$name}, so leave it out of --field.";
                }

                if ($type !== 'string') {
                    return "The filter {$name} arrives as a raw string, so its type is string (list-queries.md).";
                }

                $this->commandFields[] = ['name' => $name, 'code' => 'string', 'classes' => [], 'enum' => false];

                continue;
            }

            $resolved = $this->manifestTypeCode($type, (string) $this->resolveDomain(), null, $namespace, $this->commandImports, "the field {$name}");

            if (is_string($resolved)) {
                return $resolved;
            }

            $this->commandFields[] = [
                'name' => $name,
                'code' => $resolved['code'],
                'classes' => $resolved['classes'],
                'enum' => count($resolved['classes']) === 1 && enum_exists($resolved['classes'][0]),
            ];
        }

        return null;
    }

    /**
     * The Command's imports: Data, and what its fields name. Without fields, the stub's outline.
     */
    protected function commandImportLines(): string
    {
        if ($this->commandFields === []) {
            return "use Spatie\\LaravelData\\Attributes\\WithCast;\nuse Spatie\\LaravelData\\Casts\\EnumCast;\nuse Spatie\\LaravelData\\Data;";
        }

        $imports = ['Spatie\\LaravelData\\Data', ...array_values($this->commandImports)];

        if (in_array(true, array_column($this->commandFields, 'enum'), true)) {
            $imports = [...$imports, 'Spatie\\LaravelData\\Attributes\\WithCast', 'Spatie\\LaravelData\\Casts\\EnumCast'];
        }

        $imports = array_values(array_unique($imports));
        sort($imports);

        return implode("\n", array_map(fn (string $import): string => "use {$import};", $imports));
    }

    /**
     * The Command's constructor, one promoted property per field, an enum cast from its value.
     * Without fields, the stub's outline.
     */
    protected function commandFieldLines(): string
    {
        if ($this->commandFields === []) {
            return "        // define the command payload here, e.g.\n        // public readonly string \$name,\n        // #[WithCast(EnumCast::class)]\n        // public readonly CountryCode \$countryCode,";
        }

        return implode("\n", array_map(
            fn (array $field): string => ($field['enum'] ? "        #[WithCast(EnumCast::class)]\n" : '')."        public readonly {$field['code']} \${$field['name']},",
            $this->commandFields,
        ));
    }

    /**
     * A List Command's filters, each a raw string defaulting to ''. Without fields, the stub's
     * outline.
     */
    protected function listFilterLines(): string
    {
        if ($this->commandFields === []) {
            return "        // one raw string per filter, e.g.\n        // public readonly string \$status = '',";
        }

        return implode("\n", array_map(fn (array $field): string => "        public readonly string \${$field['name']} = '',", $this->commandFields));
    }

    /**
     * Create the command and result classes the handler was asked to carry.
     */
    protected function createPayloads(): void
    {
        if ($this->carriesCommand()) {
            $this->createFromStub(
                $this->carriesQuery() ? 'use-case-list-command.stub' : 'use-case-command.stub',
                $this->qualifyClass($this->commandName()),
                'Command',
            );
        }

        if ($this->carriesResult()) {
            $this->createFromStub(
                $this->carriesQuery() ? 'use-case-list-result.stub' : 'use-case-result.stub',
                $this->qualifyClass($this->resultName()),
                'Result',
            );
        }
    }

    /**
     * Create the read class with only its id: what the page shows, and the keys toArray() puts
     * on the wire, are written by hand.
     */
    protected function createRead(): void
    {
        $read = $this->namespacedRead();

        if ($read !== null) {
            $this->createFromStub('use-case-read.stub', $read, 'Read class');
        }
    }

    /**
     * Create the read port with the sort, criteria and row it speaks in, and the Eloquent
     * adapter that satisfies it.
     */
    protected function createQuery(): void
    {
        if (! $this->carriesQuery()) {
            return;
        }

        $this->createFromStub(
            'use-case-sort.stub',
            $this->namespacedSort(),
            'Sort',
        );

        $this->createFromStub(
            'use-case-criteria.stub',
            $this->namespacedCriteria(),
            'Criteria',
        );

        $this->createFromStub(
            'use-case-row.stub',
            $this->namespacedRow(),
            'Row',
        );

        $this->createFromStub(
            'use-case-query.stub',
            $this->namespacedQuery(),
            'Query',
        );

        $this->createFromStub(
            $this->queryStub('eloquent-query'),
            $this->namespacedAdapter(),
            'Query adapter',
        );

        $this->createQueryTest();
    }

    /**
     * Create the feature test mirroring the use case namespace under tests/Feature.
     */
    protected function createTest(): void
    {
        $path = $this->testPath();

        if ($this->files->exists($path)) {
            $this->components->warn(sprintf('Test [%s] already exists.', $this->relativePath($path)));

            return;
        }

        $handler = $this->qualifyClass($this->getNameInput());
        $crud = $this->crud() === null ? $this->designedListHandlerTest(class_basename($handler)) : $this->crudTest(class_basename($handler));

        if ($this->crud() !== null && $crud === null) {
            $this->components->warn('A value the test needs has no sample — write the cases of '.class_basename($handler).' by hand.');
        }

        $contents = $crud ?? str_replace(
            ['{{ namespacedHandler }}', '{{ handler }}', '{{ writeTodos }}'],
            [$handler, class_basename($handler), $this->writes() ? "\n    it('records what it changed in the audit log')->todo();" : ''],
            $this->files->get(WorkflowKit::stubPath('use-case-test.stub')),
        );

        $this->makeDirectory($path);
        $this->files->put($path, $contents);

        $this->components->info(sprintf('Test [%s] created successfully.', $this->relativePath($path)));
    }

    protected function testPath(): string
    {
        $segments = str_replace('\\', '/', $this->resolveDomain().'/UseCases'.$this->ownFolderNamespace());

        return base_path('tests/Feature/Application/'.$segments.'/'.$this->getNameInput().'Test.php');
    }

    /**
     * Create the feature test for the adapter, mirroring where the adapter itself lands.
     */
    protected function createQueryTest(): void
    {
        $path = $this->queryTestPath();

        if ($this->files->exists($path)) {
            $this->components->warn(sprintf('Query adapter test [%s] already exists.', $this->relativePath($path)));

            return;
        }

        $contents = str_replace(
            array_keys($this->stubReplacements()),
            array_values($this->stubReplacements()),
            $this->files->get(WorkflowKit::stubPath($this->designedList === null ? $this->queryStub('eloquent-query-test') : 'eloquent-query-test.designed.stub')),
        );

        $this->makeDirectory($path);
        $this->files->put($path, $this->sortImports($contents));

        $this->components->info(sprintf('Query adapter test [%s] created successfully.', $this->relativePath($path)));
    }

    protected function queryTestPath(): string
    {
        return base_path('tests/Feature/Infra/Persistence/Eloquent/Queries/'.$this->adapterName().'Test.php');
    }

    /**
     * Point out what the generated handler expects but that the generator did not write.
     */
    protected function warnAboutCollaborators(): void
    {
        $repository = $this->namespacedRepository();

        if ($repository !== null && ! $this->files->exists($this->getPath($repository))) {
            $this->components->warn(sprintf('Repository [%s] does not exist yet.', $repository));
        }

        $this->warnAboutMissingModel();

        $this->warnAboutMissingBinding();
    }

    /**
     * The adapter reads through the model the list is named after, and its test seeds through
     * that model's factory.
     */
    protected function warnAboutMissingModel(): void
    {
        $model = $this->namespacedModel();

        if (! $this->carriesQuery() || $model === null || class_exists($model)) {
            return;
        }

        $this->components->warn(sprintf('Model [%s] does not exist yet — %s reads through it.', $model, $this->adapterName()));
    }

    /**
     * The adapter is useless until the port resolves to it, and nothing else in the
     * generated code says so — the provider is edited by hand, as it is for repositories.
     */
    protected function warnAboutMissingBinding(): void
    {
        if (! $this->carriesQuery()) {
            return;
        }

        $this->components->warn(sprintf(
            'Bind the query in PersistenceServiceProvider::$bindings: %s::class => %s::class,',
            $this->queryName(),
            $this->adapterName(),
        ));
    }
}
