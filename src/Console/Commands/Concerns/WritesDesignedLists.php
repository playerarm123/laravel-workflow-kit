<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns;

use BackedEnum;
use Illuminate\Support\Str;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureFiles;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureReader;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureRepositoryMapping;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureTableWriter;
use ReflectionEnum;
use ReflectionNamedType;

/**
 * A list `make:use-case --query` writes whole from its design (structure.md, "CRUD mode"), where it
 * writes an outline otherwise:
 * - `--row` names the keys of the Row, after its id. Each is read from the column of the list's
 *   designed table its snake_case name leads to, the way the repository reads the root, and sent
 *   the way numbers.md and dates.md say. `createdAt` is when the row was created.
 * - `--searchable` names the text columns the search runs across.
 * - `--sortable` names the keys the list sorts by besides `created_at`, as the query string spells them.
 * - `--filter` names the backed enum each of the Command's filters settles into.
 *
 * The Row, the Sort cases, the Criteria, the handler, the adapter and the adapter's test are then
 * written with nothing left to fill in.
 */
trait WritesDesignedLists
{
    /**
     * The list's design, read, or null when no `--row` was given.
     *
     * @var array{table: string, row: list<array{name: string, code: string, read: string, wire: string, shape: string, column: string}>, rowImports: array<string, string>, adapterImports: list<string>, searchable: list<string>, sortable: list<string>, filters: list<array{name: string, alias: string, class: string, column: string, int: bool, cases: list<string>}>, columns: array<string, array<string, mixed>>, context: string, aggregate: string|null}|null
     */
    protected ?array $designedList = null;

    /**
     * Reads `--row`, `--searchable`, `--sortable` and `--filter`, or says why the list cannot be
     * written from them. It runs after the Command's fields are read, which the filters settle.
     */
    protected function readListOptions(): ?string
    {
        $this->designedList = null;
        $given = fn (string $option): array => array_values(array_map(strval(...), (array) $this->option($option)));
        [$rows, $searchable, $sortable, $filters] = [$given('row'), $given('searchable'), $given('sortable'), $given('filter')];

        if ([...$rows, ...$searchable, ...$sortable, ...$filters] === []) {
            return null;
        }

        if (! $this->carriesQuery() || $this->listSubject() === null) {
            return '--row, --searchable, --sortable and --filter write a list from its design: pass --query, on a use case named List{Items}.';
        }

        if ($rows === []) {
            return 'A list written from its design names its Row: pass --row, starting with id:string.';
        }

        $designed = $this->designedTableOfList();

        if ($designed === null) {
            return sprintf('--row reads each key from the table a context manifest designs for %s: design it first (structure.md, "Tables").', $this->listModel());
        }

        /** @var array<string, array<string, mixed>> $columns */
        $columns = array_filter(is_array($designed['table']['columns'] ?? null) ? $designed['table']['columns'] : [], is_array(...));
        $table = $designed['name'];
        $reader = new StructureReader(base_path());
        $model = (string) $this->listModel();
        $casts = $reader->tables()->models()[$model]['casts'] ?? [];
        $namespace = $this->getNamespace($this->namespacedRow());
        $rowImports = [];
        $adapterImports = [];
        $row = [];

        foreach ($rows as $index => $pair) {
            [$name, $type] = array_map(trim(...), explode(':', $pair, 2) + [1 => '']);

            if ($index === 0) {
                if ($name !== 'id' || $type !== 'string') {
                    return '--row starts with id:string, the key every row carries.';
                }

                continue;
            }

            if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1 || $type === '') {
                return "--row={$pair} is not name:Type with a camelCase name.";
            }

            if ($name === 'id' || in_array($name, array_column($row, 'name'), true)) {
                return "The row key {$name} is given twice.";
            }

            if ($name === 'createdAt') {
                if ($type !== 'string') {
                    return 'createdAt is when the row was created, which the row sends as a string (dates.md).';
                }

                if (($designed['table']['timestamps'] ?? false) !== true) {
                    return "createdAt reads {$table}.created_at, but the table keeps no timestamps.";
                }

                $row[] = ['name' => 'createdAt', 'code' => 'string', 'read' => "{}?->toIso8601String() ?? ''", 'wire' => '$this->createdAt', 'shape' => 'string', 'column' => 'created_at'];

                continue;
            }

            $resolved = $this->manifestTypeCode($type, (string) $this->resolveDomain(), null, $namespace, $rowImports, "the row key {$name}");

            if (is_string($resolved)) {
                return $resolved;
            }

            $column = Str::snake($name);
            $wire = $this->listWire($name, $resolved['code'], $resolved['classes']);

            if (! isset($columns[$column])) {
                return "The row key {$name} has no column {$column} in {$table}.";
            }

            if ($wire === null) {
                return "The row key {$name} is a {$resolved['code']}, which a row has no plain way to send (numbers.md, dates.md) — write the Row by hand.";
            }

            $read = StructureRepositoryMapping::readOf($type, $columns[$column], $casts[$column] ?? null, $designed['context'], $designed['aggregate'], $reader, $adapterImports);

            if (is_string($read)) {
                return "The row key {$name}: {$read}.";
            }

            $row[] = ['name' => $name, 'code' => $resolved['code'], 'read' => $read['read'], ...$wire, 'column' => $column];
        }

        foreach ($searchable as $column) {
            $definition = $columns[$column] ?? null;

            if (! is_array($definition) || isset($definition['enum']) || ! in_array($definition['type'] ?? null, ['string', 'char', ...StructureTableWriter::TEXTS], true)) {
                return "--searchable={$column} is no text column of {$table}, which the search runs across.";
            }
        }

        $keys = array_map(fn (array $key): string => Str::snake($key['name']), $row);
        $sorts = [];

        foreach ($sortable as $value) {
            if ($value !== 'created_at' && ! in_array($value, $keys, true)) {
                return "--sortable={$value} is no key of the row: name created_at or the snake_case key of a --row.";
            }

            if ($value !== 'created_at' && ! in_array($value, $sorts, true)) {
                $sorts[] = $value;
            }
        }

        $settled = [];

        foreach ($filters as $pair) {
            [$name, $type] = array_map(trim(...), explode(':', $pair, 2) + [1 => '']);
            $imports = [];

            if (! in_array($name, array_column($this->commandFields, 'name'), true)) {
                return "The filter {$name} arrives through the Command: pass --field={$name}:string too.";
            }

            $resolved = $this->manifestTypeCode($type, (string) $this->resolveDomain(), null, $namespace, $imports, "the filter {$name}");

            if (is_string($resolved)) {
                return $resolved;
            }

            $class = $resolved['classes'][0] ?? '';

            if (count($resolved['classes']) !== 1 || str_starts_with($resolved['code'], '?') || ! is_subclass_of($class, BackedEnum::class)) {
                return "The filter {$name} settles into a backed enum: name one, as Context/Aggregate/Name.";
            }

            if (! isset($columns[Str::snake($name)])) {
                return "The filter {$name} has no column ".Str::snake($name)." in {$table}.";
            }

            $backing = (new ReflectionEnum($class))->getBackingType();
            $settled[] = [
                'name' => $name,
                'alias' => class_basename($class),
                'class' => $class,
                'column' => Str::snake($name),
                'int' => $backing instanceof ReflectionNamedType && $backing->getName() === 'int',
                'cases' => $this->casesByValue($class),
            ];
        }

        foreach (array_column($this->commandFields, 'name') as $name) {
            if (! in_array($name, array_column($settled, 'name'), true)) {
                return "The Command's {$name} settles into nothing: pass --filter={$name}:Context/Aggregate/Enum.";
            }
        }

        $this->designedList = [
            'table' => $table,
            'row' => $row,
            'rowImports' => $rowImports,
            'adapterImports' => array_values(array_unique([...$adapterImports, ...array_column($settled, 'class')])),
            'searchable' => $searchable,
            'sortable' => $sorts,
            'filters' => $settled,
            'columns' => $columns,
            'context' => $designed['context'],
            'aggregate' => $designed['aggregate'],
        ];

        return null;
    }

    /**
     * The placeholders the list's stubs hold for what its design writes. Without a design, each one
     * is what the stub held before it had the placeholder.
     *
     * @return array<string, string>
     */
    protected function designedListReplacements(): array
    {
        $list = $this->designedList;
        $table = (string) $this->tableName();
        $sort = $this->sortName();

        if ($list === null) {
            $filter = $this->filterColumn();
            $property = Str::camel($filter);

            return [
                '{{ rowImports }}' => 'use Illuminate\\Contracts\\Support\\Arrayable;',
                '{{ rowProperties }}' => "        public readonly string \$id,\n        // describe the rest of the row here",
                '{{ rowShape }}' => '     * @return array{id: string}',
                '{{ rowArray }}' => "            'id' => \$this->id,",
                '{{ sortCases }}' => "    case CreatedAt = 'created_at';",
                '{{ criteriaImports }}' => '',
                '{{ criteriaFilters }}' => "        // one nullable enum per filter, null meaning \"do not filter\", e.g.\n        // public readonly ?SampleStatus \$status,\n",
                '{{ filterShape }}' => '',
                '{{ filterEntries }}' => "            // 'status' => \$this->status?->value,\n",
                '{{ adapterImports }}' => '',
                '{{ queryHints }}' => "            // ->with([...])  every relation toRow() reads\n            // ->where('{$table}.owner_id', \$criteria->ownerId)  the scope, first, when the list has one\n",
                '{{ filterWhens }}' => "            // one ->when() per filter, e.g.\n            // ->when(\$criteria->{$property} !== null, fn (Builder \$query) => \$query->where('{$table}.{$filter}', \$criteria->{$property}))\n",
                '{{ sortColumns }}' => "            {$sort}::CreatedAt => '{$table}.created_at',",
            ];
        }

        $uses = fn (array $classes): string => implode('', array_map(fn (string $class): string => "\nuse {$class};", $classes));
        $rowImports = ['Illuminate\\Contracts\\Support\\Arrayable', ...array_values($list['rowImports'])];
        sort($rowImports);

        return [
            '{{ rowImports }}' => implode("\n", array_map(fn (string $class): string => "use {$class};", $rowImports)),
            '{{ rowProperties }}' => implode("\n", ['        public readonly string $id,', ...array_map(fn (array $key): string => "        public readonly {$key['code']} \${$key['name']},", $list['row'])]),
            '{{ rowShape }}' => '     * @return array{'.implode(', ', ['id: string', ...array_map(fn (array $key): string => Str::snake($key['name']).": {$key['shape']}", $list['row'])]).'}',
            '{{ rowArray }}' => implode("\n", ["            'id' => \$this->id,", ...array_map(fn (array $key): string => "            '".Str::snake($key['name'])."' => {$key['wire']},", $list['row'])]),
            '{{ sortCases }}' => implode("\n", array_map(fn (string $value): string => '    case '.Str::studly($value)." = '{$value}';", ['created_at', ...$list['sortable']])),
            '{{ criteriaImports }}' => $uses(array_column($list['filters'], 'class')),
            '{{ criteriaFilters }}' => implode('', array_map(fn (array $filter): string => "        public readonly ?{$filter['alias']} \${$filter['name']},\n", $list['filters'])),
            '{{ filterShape }}' => implode('', array_map(fn (array $filter): string => Str::snake($filter['name']).': '.($filter['int'] ? 'int' : 'string').'|null, ', $list['filters'])),
            '{{ filterEntries }}' => implode('', array_map(fn (array $filter): string => "            '".Str::snake($filter['name'])."' => \$this->{$filter['name']}?->value,\n", $list['filters'])),
            '{{ adapterImports }}' => $uses($list['adapterImports']),
            '{{ queryHints }}' => '',
            '{{ filterWhens }}' => implode('', array_map(fn (array $filter): string => "            ->when(\$criteria->{$filter['name']}, fn (Builder \$query, {$filter['alias']} \${$filter['name']}) => \$query->where('{$table}.{$filter['column']}', \${$filter['name']}->value))\n", $list['filters'])),
            '{{ sortColumns }}' => implode("\n", array_map(fn (string $value): string => "            {$sort}::".Str::studly($value)." => '{$table}.{$value}',", ['created_at', ...$list['sortable']])),
            ...$this->designedListTestReplacements($list),
        ];
    }

    /**
     * The entries of the adapter's SEARCHABLE_COLUMNS, written from `--searchable`.
     */
    protected function designedSearchableColumns(): ?string
    {
        if ($this->designedList === null) {
            return null;
        }

        $table = $this->designedList['table'];

        return $this->designedList['searchable'] === []
            ? '        // the list searches no column'
            : implode("\n", array_map(fn (string $column): string => "        '{$table}.{$column}',", $this->designedList['searchable']));
    }

    /**
     * The arguments of the Row `toRow()` builds from the model, after its id.
     */
    protected function designedRowColumns(): ?string
    {
        if ($this->designedList === null) {
            return null;
        }

        $variable = '$'.Str::camel((string) $this->listModel());

        return implode('', array_map(
            fn (array $key): string => "            {$key['name']}: ".str_replace('{}', "{$variable}->{$key['column']}", $key['read']).",\n",
            $this->designedList['row'],
        ));
    }

    /**
     * The Criteria's arguments that settle each filter in the handler, replacing the outline's
     * example. An int-backed enum settles only from digits.
     */
    protected function designedFilterSettling(): ?string
    {
        if ($this->designedList === null) {
            return null;
        }

        return implode('', array_map(
            fn (array $filter): string => $filter['int']
                ? "            {$filter['name']}: is_numeric(\$command->{$filter['name']}) ? {$filter['alias']}::tryFrom((int) \$command->{$filter['name']}) : null,\n"
                : "            {$filter['name']}: {$filter['alias']}::tryFrom(\$command->{$filter['name']}),\n",
            $this->designedList['filters'],
        ));
    }

    /**
     * The enums the handler settles the filters into.
     *
     * @return list<string>
     */
    protected function designedFilterClasses(): array
    {
        return $this->designedList === null ? [] : array_column($this->designedList['filters'], 'class');
    }

    /**
     * The test of a designed list's handler, which runs it against the database: it settles each
     * value of the query string into what the list reads and echoes back, and falls back for what it
     * cannot read, so a hand-edited url still gets a page (list-queries.md). Null without a design.
     */
    protected function designedListHandlerTest(string $handler): ?string
    {
        $list = $this->designedList;

        if ($list === null) {
            return null;
        }

        $model = (string) $this->listModel();
        $rows = $this->rowsName();
        $sort = $list['sortable'][0] ?? 'created_at';
        $filter = $list['filters'][0] ?? null;
        $narrows = $filter !== null && count($filter['cases']) >= 2;
        $imports = [
            $this->qualifyClass($this->getNameInput()),
            $this->qualifyClass($this->commandName()),
            $this->namespacedRow(),
            (string) $this->namespacedModel(),
            ...($narrows ? [$filter['class']] : []),
        ];
        sort($imports);
        $value = $narrows ? (string) constant("{$filter['class']}::{$filter['cases'][0]}")->value : '';
        $filters = implode('', array_map(
            fn (array $each): string => "'".Str::snake($each['name'])."' => ".($narrows && $each === $filter ? "'{$value}'" : 'null').', ',
            $list['filters'],
        ));

        $seed = $narrows
            ? "        \$kept = {$model}::factory()->create(['{$filter['column']}' => {$filter['alias']}::{$filter['cases'][0]}]);
"
                ."        {$model}::factory()->create(['{$filter['column']}' => {$filter['alias']}::{$filter['cases'][1]}]);
"
            : "        \$kept = {$model}::factory()->create();
";

        return '<?php

'
            .implode('', array_map(fn (string $import): string => "use {$import};
", $imports))
            .'
beforeEach(function () {
'
            ."    \$this->handler = app({$handler}::class);
"
            .'});

'
            ."describe('{$handler}', function () {
"
            ."    it('settles the query string into what the list reads, and echoes back what it settled on', function () {
"
            .$seed.'
'
            ."        \$result = (\$this->handler)(new {$this->commandName()}(sort: '{$sort}', direction: 'asc', search: '  '".($narrows ? ", {$filter['name']}: '{$value}'" : '').", perPage: '25'));

"
            ."        expect(array_map(fn ({$this->rowTypeName()} \$row): string => \$row->id, \$result->{$rows}->items()))->toBe([\$kept->id])
"
            ."            ->and(\$result->sort)->toBe(['column' => '{$sort}', 'direction' => 'asc'])
"
            ."            ->and(\$result->filters)->toBe(['search' => '', {$filters}'created_from' => null, 'created_to' => null])
"
            ."            ->and(\$result->{$rows}->perPage())->toBe(25);
"
            .'    });

'
            ."    it('falls back for what it cannot read, so a hand-edited url still gets a page', function () {
"
            ."        {$model}::factory()->count(2)->create();

"
            ."        \$result = (\$this->handler)(new {$this->commandName()}(sort: 'unknown', direction: 'up'".implode('', array_map(fn (array $each): string => ", {$each['name']}: 'unknown'", $list['filters'])).", perPage: '7'));

"
            ."        expect(\$result->{$rows}->total())->toBe(2)
"
            ."            ->and(\$result->sort)->toBe(['column' => 'created_at', 'direction' => 'desc'])
"
            ."            ->and(\$result->{$rows}->perPage())->toBe(10);
"
            .'    });
'
            .'});
';
    }

    /**
     * What the designed adapter test holds beyond the contract: the filters the criteria hook
     * passes as null, the search's seed, the keys of the row, and one case per filter and per sort
     * key, each seeding two rows whose order or match it knows.
     *
     * @param  array{table: string, row: list<array{name: string, code: string, read: string, wire: string, shape: string, column: string}>, rowImports: array<string, string>, adapterImports: list<string>, searchable: list<string>, sortable: list<string>, filters: list<array{name: string, alias: string, class: string, column: string, int: bool, cases: list<string>}>, columns: array<string, array<string, mixed>>, context: string, aggregate: string|null}  $list
     * @return array<string, string>
     */
    private function designedListTestReplacements(array $list): array
    {
        $model = (string) $this->listModel();
        $sort = $this->sortName();
        $imports = [];
        $cases = '';

        foreach ($list['filters'] as $filter) {
            $imports[] = $filter['class'];
            $label = Str::lower(Str::headline($filter['name']));

            if (count($filter['cases']) < 2) {
                $cases .= "\n    it('narrows the list to the {$label} it is given')->todo();\n";

                continue;
            }

            [$kept, $other] = [$filter['alias'].'::'.$filter['cases'][0], $filter['alias'].'::'.$filter['cases'][1]];
            $cases .= "\n    it('narrows the list to the {$label} it is given', function () use (\$ids) {\n"
                ."        \$kept = {$model}::factory()->create(['{$filter['column']}' => {$kept}]);\n"
                ."        {$model}::factory()->create(['{$filter['column']}' => {$other}]);\n\n"
                ."        expect(\$ids(['{$filter['name']}' => {$kept}]))->toBe([\$kept->id]);\n"
                ."    });\n";
        }

        foreach ($list['sortable'] as $value) {
            $samples = $this->columnSamples($list['columns'][$value] ?? [], $list['context'], $list['aggregate'], $imports);
            $label = Str::lower(Str::headline($value));

            if ($samples === null) {
                $cases .= "\n    it('sorts by {$label}')->todo();\n";

                continue;
            }

            $case = "{$sort}::".Str::studly($value);
            $cases .= "\n    it('sorts by {$label}', function () use (\$ids) {\n"
                ."        \$first = {$model}::factory()->create(['{$value}' => {$samples[0]}]);\n"
                ."        \$second = {$model}::factory()->create(['{$value}' => {$samples[1]}]);\n\n"
                ."        expect(\$ids(['sort' => {$case}, 'direction' => 'asc']))->toBe([\$first->id, \$second->id])\n"
                ."            ->and(\$ids(['sort' => {$case}, 'direction' => 'desc']))->toBe([\$second->id, \$first->id]);\n"
                ."    });\n";
        }

        $imports = array_values(array_unique($imports));
        sort($imports);
        $searched = $list['searchable'][0] ?? null;

        return [
            '{{ queryTestImports }}' => implode('', array_map(fn (string $class): string => "\nuse {$class};", $imports)),
            '{{ criteriaArguments }}' => implode('', array_map(fn (array $filter): string => "    {$filter['name']}: \$overrides['{$filter['name']}'] ?? null,\n", $list['filters'])),
            '{{ seedMatching }}' => $searched === null ? '' : "    seedMatching: fn (string \$text) => {$model}::factory()->create(['{$searched}' => \$text]),\n",
            '{{ rowKeys }}' => implode(', ', array_map(fn (string $key): string => "'{$key}'", ['id', ...array_map(fn (array $key): string => Str::snake($key['name']), $list['row'])])),
            '{{ queryCases }}' => $cases,
        ];
    }

    /**
     * Two values a column holds, the first sorting before the second, as the model is given them,
     * or null when the column's kind has none. `$imports` gets an enum the values name.
     *
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $imports
     * @return array{0: string, 1: string}|null
     */
    private function columnSamples(array $definition, string $context, ?string $aggregate, array &$imports): ?array
    {
        if (is_string($definition['enum'] ?? null)) {
            $class = (new StructureReader(base_path()))->vocabularyClass($definition['enum'], $context, $aggregate);

            if ($class === null || ! is_subclass_of($class, BackedEnum::class) || count($cases = $this->casesByValue($class)) < 2) {
                return null;
            }

            $imports[] = $class;

            return [class_basename($class).'::'.$cases[0], class_basename($class).'::'.$cases[1]];
        }

        $type = $definition['type'] ?? 'string';

        return match (true) {
            in_array($type, ['string', 'char', ...StructureTableWriter::TEXTS], true) => ["'A1'", "'B2'"],
            in_array($type, StructureTableWriter::INTEGERS, true) => ['1', '2'],
            $type === 'boolean' => ['false', 'true'],
            $type === 'date' => ["'2026-01-15'", "'2026-02-20'"],
            default => null,
        };
    }

    /**
     * A backed enum's case names, in the order of their values.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return list<string>
     */
    private function casesByValue(string $enum): array
    {
        $cases = $enum::cases();
        usort($cases, fn (BackedEnum $a, BackedEnum $b): int => $a->value <=> $b->value);

        return array_map(fn (BackedEnum $case): string => $case->name, $cases);
    }

    /**
     * How the Row sends a key, and the type its `toArray()` shape gives it: a builtin as it is, an
     * enum by its value, an amount as its decimal string and a day as `Y-m-d` (numbers.md,
     * dates.md). Null for a type the row has no plain way to send, a float among them.
     *
     * @param  list<string>  $classes
     * @return array{wire: string, shape: string}|null
     */
    private function listWire(string $name, string $code, array $classes): ?array
    {
        $bare = ltrim($code, '?');
        $class = count($classes) === 1 ? $classes[0] : '';
        $backing = $class !== '' && is_subclass_of($class, BackedEnum::class) ? (new ReflectionEnum($class))->getBackingType() : null;

        $shape = match (true) {
            in_array($bare, ['string', 'int', 'bool'], true) => $bare,
            $backing instanceof ReflectionNamedType => $backing->getName(),
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Money'),
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Percent'),
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\CalendarDate') => 'string',
            default => null,
        };

        return $shape === null ? null : [
            'wire' => $this->crudAuditValue("\$this->{$name}", $code, $classes),
            'shape' => $shape.(str_starts_with($code, '?') ? '|null' : ''),
        ];
    }

    /**
     * The table a context manifest designs for the list's model, with the context and the aggregate
     * that design it.
     *
     * @return array{name: string, context: string, aggregate: string|null, table: array<string, mixed>}|null
     */
    private function designedTableOfList(): ?array
    {
        foreach ((new StructureFiles(base_path()))->designedTables() as $name => $designed) {
            if (($designed['table']['model'] ?? null) === $this->listModel()) {
                return ['name' => (string) $name, 'context' => $designed['context'], 'aggregate' => $designed['aggregate'], 'table' => $designed['table']];
            }
        }

        return null;
    }
}
