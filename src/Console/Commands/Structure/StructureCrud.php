<?php

namespace Playerarm123\LaravelWorkflowKit\Console\Commands\Structure;

use Illuminate\Support\Str;

/**
 * What a CRUD aggregate (`aggregates.{A}.crud`, structure.md) holds beyond StructureFiles'
 * crudProblems(): the use cases and the `update` behaviour have to line up with the root's state,
 * so the generators can write their bodies, and every property has to be of a type the CRUD form
 * has an input for, so the generated tests can give it a sample value. design() reads what the
 * planner hands the generators once nothing keeps the aggregate out of CRUD mode.
 */
final class StructureCrud
{
    /**
     * The types a CRUD property may have besides an enum of its own aggregate: those the CRUD form
     * has an input for (#62). Each may be nullable.
     */
    public const array TYPES = ['string', 'int', 'float', 'bool', 'Shared/Money', 'Shared/Percent', 'Shared/CalendarDate'];

    /**
     * The keys an audit entry never carries, compared without case, `_` or `-`. The same list as
     * `personal_keys` in the audit-log check's spec (audit-log.md), which a test holds them to.
     */
    public const array PERSONAL_KEYS = ['name', 'username', 'email', 'phone', 'password', 'note', 'address', 'accountnumber', 'accountname', 'token', 'secret'];

    /**
     * The amounts an audit entry records whatever their column (audit-log.md).
     */
    private const array AMOUNTS = ['Shared/Money', 'Shared/Percent'];

    /**
     * What keeps the use cases, the `update` behaviour or the state of a CRUD aggregate from being
     * written by the generators. The caller has already checked that the aggregate is CRUD.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $root  the root's entry under `entities`
     * @return list<string>
     */
    public static function problems(array $manifest, string $aggregate, array $root): array
    {
        $at = "aggregates.{$aggregate}.crud";
        $context = is_string($manifest['context'] ?? null) ? $manifest['context'] : '';
        $state = is_array($root['state'] ?? null) ? $root['state'] : [];
        $problems = [];

        foreach ($state as $property => $type) {
            if (! self::isCrudType($manifest, $aggregate, (string) $type)) {
                $problems[] = sprintf('%s: the state %s is a %s, which the CRUD form has no input for — write it by hand and leave CRUD mode', $at, $property, $type);
            }
        }

        $update = $root['behaviours']['update'] ?? null;
        $params = is_array($update) && is_array($update['params'] ?? null) ? $update['params'] : null;

        foreach ($params ?? [] as $param => $type) {
            if (! array_key_exists($param, $state) || $state[$param] !== $type) {
                $problems[] = sprintf('%s: %s::update sets the state it is given, so its %s is a property of the state, of the same type', $at, $aggregate, $param);
            }
        }

        $useCases = is_array($manifest['useCases'] ?? null) ? $manifest['useCases'] : [];
        $create = $useCases["Create{$aggregate}"] ?? null;
        $updates = $useCases["Update{$aggregate}"] ?? null;
        $delete = $useCases["Delete{$aggregate}"] ?? null;

        if (is_array($create) && ! self::writes($create, 'command', $aggregate, creates: true)) {
            $problems[] = sprintf('%s: Create%s takes a Command, creates the root and saves it through %sRepository', $at, $aggregate, $aggregate);
        }

        foreach (is_array($create['fields'] ?? null) ? $create['fields'] : [] as $field => $type) {
            if (! array_key_exists($field, $state) || $state[$field] !== self::ownType($context, $aggregate, (string) $type)) {
                $problems[] = sprintf('%s: Create%s\'s field %s is a property of the state, of the same type', $at, $aggregate, $field);
            }
        }

        if (is_array($updates)) {
            $fields = is_array($updates['fields'] ?? null) ? array_map(fn (mixed $type): string => self::ownType($context, $aggregate, (string) $type), $updates['fields']) : null;

            if (! self::writes($updates, 'command', $aggregate, creates: false)) {
                $problems[] = sprintf('%s: Update%s takes a Command and saves the root through %sRepository', $at, $aggregate, $aggregate);
            }

            if ($params === null) {
                $problems[] = sprintf('%s: Update%s changes the root through %s::update, so design that behaviour', $at, $aggregate, $aggregate);
            } elseif ($fields !== ['id' => 'string', ...$params]) {
                $problems[] = sprintf('%s: Update%s\'s fields are its id (string) and then %s::update\'s params, in order', $at, $aggregate, $aggregate);
            }
        }

        if (is_array($delete) && ! self::writes($delete, 'plain', $aggregate, creates: false)) {
            $problems[] = sprintf('%s: Delete%s is a plain use case that deletes the root through %sRepository', $at, $aggregate, $aggregate);
        }

        return $problems;
    }

    /**
     * What the planner hands the generators of a CRUD aggregate, or null when the aggregate is not
     * CRUD or something keeps it out of CRUD mode:
     * - `create`: the properties `create()` takes, which Create{A}'s fields name;
     * - `update`, `delete`: whether Update{A} and Delete{A} are designed;
     * - `audited`: the properties an audit entry records, with their types: the enums, the amounts
     *   and the unique columns, never a personal one (audit-log.md);
     * - `softDeletes`: whether the root's table keeps deleted rows.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array{create: array<string, string>, update: bool, delete: bool, audited: array<string, string>, softDeletes: bool}|null
     */
    public static function design(array $manifest, string $aggregate): ?array
    {
        if (! is_array($manifest['aggregates'][$aggregate]['crud'] ?? null) || StructureFiles::crudProblems($manifest, $aggregate) !== []) {
            return null;
        }

        /** @var array{state: array<string, string>, table: array{columns: array<string, array<string, mixed>>, softDeletes: bool}} $root */
        $root = $manifest['entities'][$aggregate];
        /** @var array<string, string> $fields */
        $fields = $manifest['useCases']["Create{$aggregate}"]['fields'];
        $audited = [];

        foreach ($root['state'] as $property => $type) {
            $bare = ltrim($type, '?');
            $column = $root['table']['columns'][Str::snake($property)] ?? [];
            $recorded = isset($manifest['enums'][$bare]) || in_array($bare, self::AMOUNTS, true) || ($column['unique'] ?? false) === true;

            if ($recorded && ! in_array(strtolower(str_replace(['_', '-'], '', Str::snake($property))), self::PERSONAL_KEYS, true)) {
                $audited[$property] = $type;
            }
        }

        return [
            'create' => array_intersect_key($root['state'], $fields),
            'update' => isset($manifest['useCases']["Update{$aggregate}"]),
            'delete' => isset($manifest['useCases']["Delete{$aggregate}"]),
            'audited' => $audited,
            'softDeletes' => $root['table']['softDeletes'],
        ];
    }

    /**
     * Whether a property's type is one the CRUD form has an input for.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    private static function isCrudType(array $manifest, string $aggregate, string $type): bool
    {
        $bare = ltrim($type, '?');
        $enum = $manifest['enums'][$bare] ?? null;

        return in_array($bare, self::TYPES, true) || (is_array($enum) && ($enum['aggregate'] ?? null) === $aggregate);
    }

    /**
     * A use case's field type as the root's state writes it: a class of the aggregate by its name.
     */
    private static function ownType(string $context, string $aggregate, string $type): string
    {
        $prefix = "{$context}/{$aggregate}/";
        $nullable = str_starts_with($type, '?') ? '?' : '';
        $bare = ltrim($type, '?');

        return $nullable.(str_starts_with($bare, $prefix) ? substr($bare, strlen($prefix)) : $bare);
    }

    /**
     * Whether a use case has the shape CRUD writes its body for, saving through the root's own
     * repository.
     *
     * @param  array<array-key, mixed>  $useCase
     */
    private static function writes(array $useCase, string $shape, string $aggregate, bool $creates): bool
    {
        return ($useCase['shape'] ?? null) === $shape
            && ($useCase['query'] ?? null) === false
            && ($useCase['creates'] ?? null) === $creates
            && in_array($aggregate, is_array($useCase['repositories'] ?? null) ? $useCase['repositories'] : [], true);
    }
}
