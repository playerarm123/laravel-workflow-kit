<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\EditsEntityClass;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\ResolvesDomain;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\ResolvesManifestTypes;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns\WritesCrudCode;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureReader;

/**
 * Adds a behaviour or an assertion to an entity that exists, which is how `kit:apply` builds a
 * method the structure manifest lists (structure.md). A name that starts with `assert` is an
 * assertion and lands at the end of the entity's Asserting Section; any other is a behaviour and
 * lands at the end of its Behavior Section. The method returns void, its body is left empty for a
 * person to write, and every exception it is meant to throw is named in `@throws`. The entity's
 * Unit test gets a `describe()` for the method with a todo for the case that passes and one per
 * exception (testing.md).
 *
 * Parameters and exceptions are written the way the manifest writes them: a builtin, a class of
 * the same aggregate by its name, `Shared/Name`, or `Context/Aggregate/Name`. A variadic
 * parameter's type starts with `...`.
 *
 * `--assigns` writes the body of a CRUD aggregate's `update` (structure.md, "CRUD mode"): each
 * parameter sets the property of its name. Its Unit test, made ready by `make:entity-state
 * --on-create`, gets a real case that changes each one.
 */
#[Signature('make:entity-method {entity : The entity name, without the Entity suffix} {method : The camelCase method name, assert* for an assertion} {--domain= : Context/Aggregate that owns the entity} {--param=* : A parameter as name:Type, in order} {--throws=* : An exception the method throws, named as the manifest names it} {--assigns : For a CRUD aggregate: set the property of each parameter\'s name, and test it}')]
#[Description('Add a behaviour or an assertion to a domain entity, and its test todos')]
class MakeEntityMethodCommand extends Command
{
    use EditsEntityClass, ResolvesDomain, ResolvesManifestTypes, WritesCrudCode;

    public function __construct(
        protected Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->forgetResolvedDomain();

        $domain = $this->resolveDomain();

        if ($domain === null) {
            $this->reportMissingDomain();

            return self::FAILURE;
        }

        $segments = explode('\\', $domain);

        if (count($segments) !== 2 || $segments[0] === self::SHARED_KERNEL) {
            $this->components->error('An entity belongs to an aggregate: pass --domain={Context}/{Aggregate}.');

            return self::FAILURE;
        }

        [$context, $aggregate] = $segments;
        $entity = Str::of((string) $this->argument('entity'))->studly()->chopEnd('Entity')->toString();
        $method = (string) $this->argument('method');
        $namespace = "App\\Domain\\{$context}\\{$aggregate}".($entity === $aggregate ? '' : '\\Entities');
        $path = app_path(str_replace('\\', '/', Str::after($namespace, 'App\\'))."/{$entity}Entity.php");

        $refusal = match (true) {
            preg_match('/^[a-z][A-Za-z0-9]*$/', $method) !== 1 => "The method {$method} is not a camelCase name.",
            ! $this->files->exists($path) => "{$entity}Entity is not built yet — run `make:entity {$entity} --domain={$context}/{$aggregate}".($entity === $aggregate ? '' : ' --child').'` first.',
            preg_match('/function\s+'.$method.'\s*\(/', $this->files->get($path)) === 1 => "{$entity}Entity already has {$method}().",
            default => null,
        };

        $imports = [];
        $resolved = [];
        $parameters = $refusal === null ? $this->parameters($context, $aggregate, $namespace, $imports, $resolved) : [];
        $exceptions = $refusal === null && is_array($parameters) ? $this->exceptions($context, $aggregate, $namespace, $imports) : [];
        $refusal ??= is_string($parameters) ? $parameters : (is_string($exceptions) ? $exceptions : null);
        $refusal ??= $this->option('assigns') && is_array($exceptions) ? $this->assignsRefusal($this->files->get($path), $entity, $resolved, $exceptions) : null;

        if ($refusal !== null || ! is_array($parameters) || ! is_array($exceptions)) {
            $this->components->error((string) $refusal);

            return self::FAILURE;
        }

        $assertion = StructureReader::isAssertion($method);
        $code = $this->files->get($path);
        $code = $this->withImports($code, $imports);
        $body = $this->option('assigns') && $resolved !== [] ? array_map(fn (string $name): string => "\$this->{$name} = \${$name};", array_keys($resolved)) : ['//'];
        $code = $this->withMethod($code, $assertion ? self::ASSERTIONS : self::BEHAVIOURS, $this->methodCode($method, $parameters, array_keys($exceptions), $body), $entity);
        $this->files->put($path, $code);

        $this->components->info(sprintf('%s [%s] added to %sEntity.', $assertion ? 'Assertion' : 'Behaviour', $method, $entity));

        if (! $this->option('assigns') || ! $this->addAssignsTest($namespace, $entity, $method, $resolved)) {
            $this->addTest($namespace, $entity, $method, array_keys($exceptions));
        }

        return self::SUCCESS;
    }

    protected function domainSubject(): string
    {
        return 'entity';
    }

    protected function ownedByAggregate(): bool
    {
        return true;
    }

    /**
     * Each `--param` as the code it declares, or what is wrong with one. `$resolved` gets each
     * parameter's type by its name.
     *
     * @param  array<string, string>  $imports
     * @param  array<string, array{code: string, classes: list<string>, variadic: bool}>  $resolved
     * @return list<string>|string
     */
    private function parameters(string $context, string $aggregate, string $namespace, array &$imports, array &$resolved): array|string
    {
        $parameters = [];
        $names = [];

        foreach ((array) $this->option('param') as $param) {
            [$name, $type] = array_map(trim(...), explode(':', (string) $param, 2) + [1 => '']);

            if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1 || $type === '') {
                return "The parameter {$param} is not name:Type with a camelCase name.";
            }

            if (in_array($name, $names, true)) {
                return "The parameter {$name} is given twice.";
            }

            $variadic = str_starts_with($type, '...');
            $type = $this->manifestTypeCode($variadic ? substr($type, 3) : $type, $context, $aggregate, $namespace, $imports, "the parameter {$name}");

            if (is_string($type)) {
                return $type;
            }

            $names[] = $name;
            $parameters[] = $type['code'].' '.($variadic ? '...' : '').'$'.$name;
            $resolved[$name] = [...$type, 'variadic' => $variadic];
        }

        return $parameters;
    }

    /**
     * Each `--throws` by the name the code uses, or what is wrong with one.
     *
     * @param  array<string, string>  $imports
     * @return array<string, string>|string
     */
    private function exceptions(string $context, string $aggregate, string $namespace, array &$imports): array|string
    {
        $reader = new StructureReader(base_path());
        $exceptions = [];

        foreach ((array) $this->option('throws') as $throws) {
            $class = $reader->exceptionClass((string) $throws, $context, $aggregate);

            if ($class === null) {
                return "The exception {$throws} is not built yet — build it first.";
            }

            $alias = class_basename($class);

            if (isset($imports[$alias]) && $imports[$alias] !== $class) {
                return "The method names {$alias} from two places — write one of them by hand.";
            }

            if (Str::beforeLast($class, '\\') !== $namespace) {
                $imports[$alias] = $class;
            }

            $exceptions[$alias] = $class;
        }

        ksort($exceptions);

        return $exceptions;
    }

    /**
     * @param  list<string>  $parameters
     * @param  list<string>  $exceptions
     * @param  list<string>  $body
     */
    private function methodCode(string $method, array $parameters, array $exceptions, array $body): string
    {
        $docblock = $exceptions === [] ? '' : "    /**\n".implode('', array_map(fn (string $exception): string => "     * @throws {$exception}\n", $exceptions))."     */\n";

        return $docblock."    public function {$method}(".implode(', ', $parameters)."): void\n    {\n".implode('', array_map(fn (string $line): string => "        {$line}\n", $body))."    }\n";
    }

    /**
     * Why the method cannot set the property of each parameter's name: it throws, a parameter is
     * variadic, or the entity holds no property of that name and type.
     *
     * @param  array<string, array{code: string, classes: list<string>, variadic: bool}>  $resolved
     * @param  array<string, string>  $exceptions
     */
    private function assignsRefusal(string $code, string $entity, array $resolved, array $exceptions): ?string
    {
        if ($exceptions !== []) {
            return 'A method that only sets its parameters throws nothing: drop --throws or --assigns.';
        }

        $promoted = preg_match('/function __construct\((.*?)\)\s*\{/s', $code, $match) === 1 ? $match[1] : '';

        foreach ($resolved as $name => $type) {
            if ($type['variadic'] || preg_match('/\bprivate\s+(readonly\s+)?'.preg_quote($type['code'], '/').'\s+\$'.$name.'\b/', $promoted) !== 1) {
                return "{$entity}Entity holds no {$type['code']} \${$name} for --assigns to set: add it to the state first.";
            }
        }

        return null;
    }

    /**
     * Adds a real case of the method to an entity's Unit test made ready by `make:entity-state
     * --on-create`: the entity as `$this->stored` builds it, changed through the method, holds each
     * new value. False when the test is not ready, or a parameter has no sample value.
     *
     * @param  array<string, array{code: string, classes: list<string>, variadic: bool}>  $resolved
     */
    private function addAssignsTest(string $namespace, string $entity, string $method, array $resolved): bool
    {
        $path = base_path('tests/Unit/'.str_replace('\\', '/', Str::after($namespace, 'App\\'))."/{$entity}EntityTest.php");
        $code = $this->files->exists($path) ? $this->files->get($path) : '';
        $variable = Str::camel($entity);
        $arguments = [];
        $expectations = [];
        $imports = [];

        if (preg_match('/^\s*\$this->stored = \[$/m', $code) !== 1 || $resolved === []) {
            return false;
        }

        foreach ($resolved as $name => $type) {
            $sample = $this->crudSample($type['code'], $type['classes'], 1);

            if ($sample === null) {
                return false;
            }

            $arguments[] = "                {$name}: {$sample['code']},";
            $expectations[] = ($expectations === [] ? "            expect(\${$variable}->{$name}())" : "                ->and(\${$variable}->{$name}())")."->toEqual({$sample['code']})";
            $imports = [...$imports, ...$sample['imports']];
        }

        $lines = $this->withInBlock(explode("\n", rtrim($code, "\n")), "/^describe\\('/", [
            "    describe('{$method}()', function () {",
            "        it('sets each property it is given', function () {",
            "            \${$variable} = {$entity}Entity::reconstitute(...\$this->stored);",
            '',
            "            \${$variable}->{$method}(",
            ...$arguments,
            '            );',
            '',
            ...array_slice($expectations, 0, -1),
            end($expectations).';',
            '        });',
            '    });',
        ]);

        if ($lines === null) {
            return false;
        }

        $this->files->put($path, $this->withImports(implode("\n", $lines), $imports)."\n");
        $this->components->info('Test ['.Str::after($path, base_path().DIRECTORY_SEPARATOR)."] gained a case of {$method}() for each property it sets.");

        return true;
    }

    /**
     * Adds the method's `describe()` to the entity's Unit test, at the end of its outer block.
     *
     * @param  list<string>  $exceptions
     */
    private function addTest(string $namespace, string $entity, string $method, array $exceptions): void
    {
        $path = base_path('tests/Unit/'.str_replace('\\', '/', Str::after($namespace, 'App\\'))."/{$entity}EntityTest.php");
        $relative = Str::after($path, base_path().DIRECTORY_SEPARATOR);

        if (! $this->files->exists($path)) {
            $this->components->warn("Test [{$relative}] does not exist — write the cases of {$method}() by hand.");

            return;
        }

        $code = rtrim($this->files->get($path), "\n");
        $close = strrpos($code, "\n});");

        if ($close === false) {
            $this->components->warn("Test [{$relative}] has no outer describe() to add {$method}() to — write its cases by hand.");

            return;
        }

        $cases = [
            "        it('succeeds when its rules hold')->todo();",
            ...array_map(fn (string $exception): string => "        it('throws {$exception}')->todo();", $exceptions),
        ];
        $describe = "\n\n    describe('{$method}()', function () {\n".implode("\n\n", $cases)."\n    });";

        $this->files->put($path, substr($code, 0, $close).$describe.substr($code, $close)."\n");

        $this->components->info("Test [{$relative}] gained the cases of {$method}().");
    }
}
