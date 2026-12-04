<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands\Concerns;

use Illuminate\Support\Str;
use UnitEnum;

/**
 * The code the generators write for a CRUD aggregate (structure.md, "CRUD mode") where they write
 * a todo otherwise: a sample value of each property for the tests, and what an audit entry records
 * of it. A CRUD property is of a type the CRUD form has an input for (StructureCrud::TYPES or an
 * enum), so each one has a sample.
 */
trait WritesCrudCode
{
    /**
     * The id the generated entity tests build their entity with.
     */
    protected const string CRUD_SAMPLE_ID = '0199a000-0000-7000-8000-000000000001';

    /**
     * A sample value of a resolved type, as code, with the classes it names by alias. The two
     * variants differ, so a test of a change can tell the new value from the old one. Null when
     * the type has none.
     *
     * @param  list<string>  $classes  what `manifestTypeCode()` resolved the type to
     * @return array{code: string, imports: array<string, string>}|null
     */
    protected function crudSample(string $code, array $classes, int $variant): ?array
    {
        $builtin = match (ltrim($code, '?')) {
            'string' => $variant === 0 ? "'A1'" : "'B2'",
            'int' => $variant === 0 ? '1' : '2',
            'float' => $variant === 0 ? '1.5' : '2.5',
            'bool' => $variant === 0 ? 'true' : 'false',
            default => null,
        };

        if ($builtin !== null || count($classes) !== 1) {
            return $builtin === null ? null : ['code' => $builtin, 'imports' => []];
        }

        $class = $classes[0];
        $alias = class_basename($class);
        $value = match (true) {
            enum_exists($class) => $this->caseOf($class, $alias, $variant),
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Money') => $variant === 0 ? "{$alias}::from(1000)" : "{$alias}::from(2500)",
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Percent') => $variant === 0 ? "{$alias}::fromBasisPoints(1250)" : "{$alias}::fromBasisPoints(500)",
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\CalendarDate') => $variant === 0 ? "{$alias}::of(2026, 1, 15)" : "{$alias}::of(2026, 2, 20)",
            default => null,
        };

        return $value === null ? null : ['code' => $value, 'imports' => [$alias => $class]];
    }

    /**
     * What an audit entry records of a value read through `$expression`: an enum's value, an
     * amount as written, a date as a string, anything else as it is (audit-log.md).
     *
     * @param  list<string>  $classes
     */
    protected function crudAuditValue(string $expression, string $code, array $classes): string
    {
        $arrow = str_starts_with($code, '?') ? '?->' : '->';
        $class = count($classes) === 1 ? $classes[0] : '';

        return match (true) {
            $class !== '' && enum_exists($class) => "{$expression}{$arrow}value",
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Money') => "{$expression}{$arrow}toMajorUnit()",
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\Percent') => "{$expression}{$arrow}toPercent()",
            str_ends_with($class, '\\Domain\\Shared\\ValueObjects\\CalendarDate') => "{$expression}{$arrow}toString()",
            default => $expression,
        };
    }

    /**
     * The key an audit entry records a property under.
     */
    protected function crudAuditKey(string $property): string
    {
        return Str::snake($property);
    }

    /**
     * An entity's Unit test made ready for CRUD cases: the todos `make:entity` writes for rules a
     * CRUD aggregate does not have are gone, and a `beforeEach()` holds what `create()` and
     * `reconstitute()` are given, which each property adds itself to. A test already made ready is
     * left as it is; null when the test is not laid out the way `make:entity` writes it.
     *
     * @param  list<string>  $lines
     * @return list<string>|null
     */
    protected function withCrudSetup(array $lines): ?array
    {
        foreach ($lines as $line) {
            if (preg_match('/^\s*\$this->stored = \[$/', $line) === 1) {
                return $lines;
            }
        }

        foreach (["it('builds the entity from valid attributes')->todo();", "it('refuses an attribute that breaks its rule')->todo();", "it('rebuilds the entity exactly as it was stored')->todo();"] as $todo) {
            $at = array_search("        {$todo}", $lines, true);

            if (! is_int($at)) {
                continue;
            }

            array_splice($lines, $at, 1);

            if (($lines[$at] ?? null) === '' && ($lines[$at - 1] === '' || str_ends_with($lines[$at - 1], '{'))) {
                array_splice($lines, $at, 1);
            } elseif ($lines[$at - 1] === '' && trim($lines[$at] ?? '') === '});') {
                array_splice($lines, $at - 1, 1);
            }
        }

        $outer = null;

        foreach ($lines as $index => $line) {
            if (preg_match("/^describe\\('/", $line) === 1) {
                $outer = $index;

                break;
            }
        }

        if ($outer === null) {
            return null;
        }

        $id = "            'id' => '".self::CRUD_SAMPLE_ID."',";

        array_splice($lines, $outer + 1, 0, [
            '    beforeEach(function () {',
            '        // what create() and reconstitute() are given in these cases',
            '        $this->created = [',
            $id,
            '        ];',
            '        $this->stored = [',
            $id,
            '        ];',
            '    });',
            '',
        ]);

        return $lines;
    }

    /**
     * The lines with more added at the end of the block a line matching `$opener` opens, before
     * the line that closes it at the opener's indent. A case is a blank line apart from the one
     * before it; an entry of an array (`$gap` false) is not. Null when there is no such block.
     *
     * @param  list<string>  $lines
     * @param  list<string>  $inserted
     * @return list<string>|null
     */
    protected function withInBlock(array $lines, string $opener, array $inserted, string $closer = '});', bool $gap = true): ?array
    {
        $open = null;

        foreach ($lines as $index => $line) {
            if (preg_match($opener, $line) === 1) {
                $open = $index;

                break;
            }
        }

        if ($open === null) {
            return null;
        }

        $indent = substr($lines[$open], 0, strlen($lines[$open]) - strlen(ltrim($lines[$open])));

        foreach (array_slice($lines, $open + 1, preserve_keys: true) as $index => $line) {
            if ($line === $indent.$closer) {
                array_splice($lines, $index, 0, $gap && $index !== $open + 1 ? ['', ...$inserted] : $inserted);

                return $lines;
            }
        }

        return null;
    }

    /**
     * The first case of an enum, or its last for the second variant.
     */
    private function caseOf(string $enum, string $alias, int $variant): ?string
    {
        /** @var list<UnitEnum> $cases */
        $cases = $enum::cases();
        $case = $variant === 0 ? ($cases[0] ?? null) : end($cases);

        return $case instanceof UnitEnum ? "{$alias}::{$case->name}" : null;
    }
}
