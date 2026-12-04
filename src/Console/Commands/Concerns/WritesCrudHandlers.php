<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns;

use Illuminate\Support\Str;

/**
 * The Create, Update and Delete handlers of a CRUD aggregate (structure.md, "CRUD mode"), which
 * `make:use-case --crud` writes whole where it writes todos otherwise: each one changes the root
 * through its repository and records `{subject}.created`, `.changed` or `.deleted` in the same
 * transaction (audit-log.md), and its test runs it for real. `--audit` names the properties the
 * entry records, `--create-field` what the root's `create()` takes, both typed as the root's state
 * writes them.
 */
trait WritesCrudHandlers
{
    use WritesCrudCode;

    /**
     * `--audit` and `--create-field`, read: each property by name, with its type's code and classes.
     *
     * @var array{audit: array<string, array{code: string, classes: list<string>}>, create: array<string, array{code: string, classes: list<string>}>}
     */
    protected array $crudProperties = ['audit' => [], 'create' => []];

    /**
     * What `--crud` asks for: create, update, delete, or null.
     */
    protected function crud(): ?string
    {
        $crud = $this->option('crud');

        return is_string($crud) && $crud !== '' ? $crud : null;
    }

    /**
     * Reads `--audit` and `--create-field`, or says why `--crud` cannot be written: the handler has
     * to have the shape its body needs.
     */
    protected function readCrudOptions(): ?string
    {
        $this->crudProperties = ['audit' => [], 'create' => []];
        $crud = $this->crud();

        if ($crud === null) {
            return filled($this->option('audit')) || filled($this->option('create-field')) ? 'Only --crud uses --audit and --create-field.' : null;
        }

        $refusal = match (true) {
            ! in_array($crud, ['create', 'update', 'delete'], true) => "--crud is create, update or delete, not {$crud}.",
            $this->repositoryName() === null => '--crud changes the root through its repository: pass --repo.',
            $crud === 'create' && ! ($this->creates() && $this->carriesCommand() && ! $this->carriesResult()) => '--crud=create takes a Command, mints the id and hands it back: pass --command --creates.',
            $crud === 'update' && ! ($this->carriesCommand() && ! $this->carriesResult() && in_array('id', array_column($this->commandFields, 'name'), true)) => '--crud=update takes a Command that carries the id: pass --command and --field=id:string.',
            $crud === 'delete' && ($this->carriesCommand() || $this->creates()) => '--crud=delete takes the id alone: pass --plain.',
            default => null,
        };

        if ($refusal !== null) {
            return $refusal;
        }

        $aggregate = $this->crudAggregate();
        $namespace = $this->rootNamespace().'Domain\\'.$this->resolveDomain().'\\'.$aggregate;

        foreach (['audit' => 'audit', 'create' => 'create-field'] as $key => $option) {
            foreach ((array) $this->option($option) as $given) {
                [$name, $type] = array_map(trim(...), explode(':', (string) $given, 2) + [1 => '']);
                $imports = [];
                $resolved = preg_match('/^[a-z][A-Za-z0-9]*$/', $name) === 1 && $type !== ''
                    ? $this->manifestTypeCode($type, (string) $this->resolveDomain(), $aggregate, $namespace, $imports, "the property {$name}")
                    : "--{$option}={$given} is not name:Type with a camelCase name.";

                if (is_string($resolved)) {
                    return $resolved;
                }

                $this->crudProperties[$key][$name] = $resolved;
            }
        }

        return null;
    }

    /**
     * The aggregate whose root the handler changes, which its repository is named after.
     */
    protected function crudAggregate(): string
    {
        return (string) Str::of((string) $this->repositoryName())->chopEnd('Repository');
    }

    protected function namespacedCrudEntity(): string
    {
        return $this->rootNamespace().'Domain\\'.$this->resolveDomain().'\\'.$this->crudAggregate().'\\'.$this->crudAggregate().'Entity';
    }

    /**
     * The body of a CRUD handler. The transaction call is split in two for the reason
     * writingHandlerBody() gives.
     */
    protected function crudHandlerBody(): string
    {
        $variable = '$'.Str::camel($this->crudAggregate());
        $record = $this->crudRecord($variable);
        $fields = array_values(array_filter(array_column($this->commandFields, 'name'), fn (string $name): bool => $name !== 'id'));
        $arguments = implode('', array_map(fn (string $name): string => "                {$name}: \$command->{$name},\n", $fields));

        return match ($this->crud()) {
            'create' => "        \$id = \$this->ids->next();\n\n"
                .'        return DB::transaction'."(function () use (\$command, \$id) {\n"
                ."            {$variable} = ".$this->crudAggregate()."Entity::create(\n"
                ."                id: \$id,\n"
                .$arguments
                ."            );\n\n"
                ."            \$this->repo->save({$variable});\n"
                .$record
                ."\n            return \$id;\n"
                .'        });',
            'update' => '        DB::transaction'."(function () use (\$command) {\n"
                ."            {$variable} = \$this->repo->getById(\$command->id);\n"
                ."            {$variable}->update(\n"
                .$arguments
                ."            );\n\n"
                ."            \$this->repo->update({$variable});\n"
                .$record
                .'        });',
            default => '        DB::transaction'."(function () use (\$id) {\n"
                ."            {$variable} = \$this->repo->getById(\$id);\n\n"
                ."            \$this->repo->delete({$variable});\n"
                .$record
                .'        });',
        };
    }

    /**
     * The `record()` call of a CRUD handler: the fixed event, and what `--audit` names.
     */
    protected function crudRecord(string $variable): string
    {
        $event = $this->auditSubject().'.'.match ($this->crud()) {
            'create' => 'created',
            'update' => 'changed',
            default => 'deleted',
        };
        $data = $this->crudData($variable, '                ');

        return "            \$this->audit->record('{$event}', {$variable}".($data === '' ? '' : ", [\n{$data}            ]").");\n";
    }

    /**
     * The entries of an audit entry's `$data`, read off the root through `$variable`.
     */
    protected function crudData(string $variable, string $indent): string
    {
        $lines = '';

        foreach ($this->crudProperties['audit'] as $name => $type) {
            $lines .= $indent."'".$this->crudAuditKey($name)."' => ".$this->crudAuditValue("{$variable}->{$name}()", $type['code'], $type['classes']).",\n";
        }

        return $lines;
    }

    /**
     * The test of a CRUD handler, which runs it against the database and reads the root and the
     * audit entry back, or null when a value it needs has no sample, so the todos stay.
     */
    protected function crudTest(string $handler): ?string
    {
        $aggregate = $this->crudAggregate();
        $variable = '$'.Str::camel($aggregate);
        $repository = $this->namespacedRepository();
        $imports = [
            $this->qualifyClass($this->getNameInput()),
            ...($this->carriesCommand() ? [$this->qualifyClass($this->commandName())] : []),
            (string) $repository,
            $this->rootNamespace().'Models\\AuditEntry',
        ];
        $given = $this->crud() === 'delete' ? [] : $this->crudGiven($this->crud() === 'create' ? 0 : 1, $imports);
        $seed = $this->crud() === 'create' ? [] : $this->crudSeed($imports);

        if ($given === null || $seed === null) {
            return null;
        }

        $run = match ($this->crud()) {
            'create' => "        \$id = (\$this->handler)(new {$this->commandName()}(\n".implode('', array_map(fn (string $name, string $code): string => "            {$name}: {$code},\n", array_keys($given), $given))."        ));\n",
            'update' => "        (\$this->handler)(new {$this->commandName()}(\n            id: \$this->id,\n".implode('', array_map(fn (string $name, string $code): string => "            {$name}: {$code},\n", array_keys($given), $given))."        ));\n",
            default => "        (\$this->handler)(\$this->id);\n",
        };
        $id = $this->crud() === 'create' ? '$id' : '$this->id';
        $read = "        {$variable} = app(".class_basename((string) $repository)."::class)->getById({$id});\n";
        $checks = array_map(fn (string $name, string $code): string => "->toEqual({$code})", array_keys($given), $given);
        $values = array_map(fn (string $name): string => "{$variable}->{$name}()", array_keys($given));
        $expect = '';

        foreach ($values as $index => $value) {
            $expect .= ($index === 0 ? "        expect({$value})" : "\n            ->and({$value})").$checks[$index];
        }

        [$title, $outcome] = match ($this->crud()) {
            'create' => ["saves a new {$this->crudNoun()} with what it is given", "\n{$read}\n{$expect};\n"],
            'update' => ["changes the {$this->crudNoun()} it is given", "\n{$read}\n{$expect};\n"],
            default => ["deletes the {$this->crudNoun()} it is given", "\n        expect(app(".class_basename((string) $repository)."::class)->findById(\$this->id))->toBeNull();\n"],
        };
        $data = $this->crudData($variable, '                ');
        $before = $this->crud() === 'delete' ? $read."\n" : '';
        $after = $this->crud() === 'delete' ? '' : "\n".$read;
        $event = $this->auditSubject().'.'.match ($this->crud()) {
            'create' => 'created',
            'update' => 'changed',
            default => 'deleted',
        };
        $imports = array_values(array_unique($imports));
        sort($imports);

        return "<?php\n\n"
            .implode('', array_map(fn (string $import): string => "use {$import};\n", $imports))
            ."\nbeforeEach(function () {\n"
            ."    \$this->handler = app({$handler}::class);\n"
            .implode('', $seed)
            ."});\n\n"
            ."describe('{$handler}', function () {\n"
            ."    it('{$title}', function () {\n"
            .$run
            .$outcome
            ."    });\n\n"
            ."    it('records what it changed in the audit log', function () {\n"
            .$before
            .$run
            .$after
            ."\n        \$entry = AuditEntry::query()->sole();\n\n"
            ."        expect(\$entry->event)->toBe('{$event}')\n"
            ."            ->and(\$entry->subject_id)->toBe({$id})\n"
            .($data === '' ? "            ->and(\$entry->data)->toBe([]);\n" : "            ->and(\$entry->data)->toEqual([\n{$data}            ]);\n")
            ."    });\n"
            ."});\n";
    }

    /**
     * What the Command is given in the test, each field but the id by a sample of its variant,
     * or null when one has none. `$imports` gets the classes the samples name.
     *
     * @param  list<string>  $imports
     * @return array<string, string>|null
     */
    private function crudGiven(int $variant, array &$imports): ?array
    {
        $given = [];

        foreach ($this->commandFields as $field) {
            if ($field['name'] === 'id') {
                continue;
            }

            $sample = $this->crudSample($field['code'], $field['classes'], $variant);

            if ($sample === null) {
                return null;
            }

            $given[$field['name']] = $sample['code'];
            $imports = [...$imports, ...array_values($sample['imports'])];
        }

        return $given;
    }

    /**
     * The lines of the test's `beforeEach()` that save a root for the handler to change, built
     * through `create()` with a sample of each property it takes, or null when one has none.
     *
     * @param  list<string>  $imports
     * @return list<string>|null
     */
    private function crudSeed(array &$imports): ?array
    {
        $arguments = '';

        foreach ($this->crudProperties['create'] as $name => $type) {
            $sample = $this->crudSample($type['code'], $type['classes'], 0);

            if ($sample === null) {
                return null;
            }

            $arguments .= "        {$name}: {$sample['code']},\n";
            $imports = [...$imports, ...array_values($sample['imports'])];
        }

        $imports = [...$imports, $this->namespacedCrudEntity(), $this->namespacedIdGenerator()];

        return [
            "    \$this->id = app(IdGenerator::class)->next();\n\n",
            '    app('.class_basename((string) $this->namespacedRepository()).'::class)->save('.$this->crudAggregate()."Entity::create(\n",
            "        id: \$this->id,\n",
            $arguments,
            "    ));\n",
        ];
    }

    /**
     * The root as the test titles call it: `Crate` is a crate.
     */
    private function crudNoun(): string
    {
        return Str::lower(Str::headline($this->crudAggregate()));
    }
}
