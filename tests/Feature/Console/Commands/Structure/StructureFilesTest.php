<?php

use Illuminate\Support\Facades\File;
use Playerarm123\LaravelWorkflowKit\Console\Commands\Structure\StructureFiles;

/**
 * A root of its own under storage, so these cases never touch the project's `.kit/structure`.
 */
function samplingStructureFilesRoot(): string
{
    return storage_path('framework/testing/sampling-structure-files');
}

/**
 * @return array<string, mixed>
 */
function samplingStructureManifest(): array
{
    return [
        'context' => 'Shipping',
        'useCases' => [
            'ShipCrate' => ['repositories' => ['Crate', 'Billing/Invoice'], 'shape' => 'command', 'returns' => 'void', 'creates' => false, 'query' => false],
        ],
        'aggregates' => [
            'Pallet' => ['repository' => false, 'children' => []],
            'Crate' => ['children' => ['Lid'], 'repository' => true],
        ],
        'services' => [],
        'applicationServices' => [
            'ResolveShipper' => ['exception' => false, 'repositories' => ['Crate', 'Billing/Invoice'], 'actor' => true, 'shape' => 'data'],
        ],
        'ports' => [],
        'valueObjects' => [
            'Weight' => ['fields' => ['unit' => 'WeightUnit', 'amount' => 'int'], 'aggregate' => 'Crate'],
        ],
        'enums' => [
            'WeightUnit' => ['aggregate' => 'Crate', 'backing' => 'string', 'cases' => ['Kilogram' => 'kg', 'Gram' => 'g']],
            'CrateStatus' => ['aggregate' => 'Crate', 'backing' => 'string', 'cases' => ['Open' => 'open', 'Sealed' => 'sealed', 'Shipped' => 'shipped'], 'transitions' => [
                'Shipped' => [],
                'Open' => ['Shipped', 'Sealed'],
                'Sealed' => ['Shipped'],
            ]],
        ],
        'exceptions' => [
            'CrateSealedException' => ['useCase' => null, 'kind' => 'refusal', 'aggregate' => 'Crate'],
        ],
        'entities' => [
            'Lid' => ['aggregate' => 'Crate', 'behaviours' => ['open' => ['throws' => [], 'params' => []]], 'assertions' => []],
            'Crate' => [
                'assertions' => ['assertIsOpen' => ['params' => [], 'throws' => ['CrateSealedException']]],
                'behaviours' => [
                    'seal' => ['params' => ['weight' => 'Weight', 'note' => '?string'], 'throws' => ['Shared/InvalidMoneyException', 'CrateSealedException']],
                    'label' => ['params' => [], 'throws' => []],
                ],
                'state' => ['weight' => '?Weight', 'status' => 'CrateStatus'],
                'aggregate' => 'Crate',
            ],
        ],
    ];
}

/**
 * A context with one aggregate in CRUD mode, as the screen would design it (structure.md).
 *
 * @return array<string, mixed>
 */
function samplingCrudManifest(): array
{
    return [
        'context' => 'Shipping',
        'aggregates' => ['Crate' => ['children' => [], 'repository' => true, 'crud' => ['access' => 'signed-in']]],
        'services' => [],
        'applicationServices' => [],
        'ports' => [],
        'useCases' => [
            'CreateCrate' => ['shape' => 'command', 'returns' => 'string', 'creates' => true, 'query' => false, 'repositories' => ['Crate'], 'fields' => ['name' => 'string', 'grade' => 'Shipping/Crate/CrateGrade', 'price' => 'Shared/Money']],
            'ListCrates' => ['shape' => 'command-result', 'returns' => 'result', 'creates' => false, 'query' => true, 'repositories' => [], 'fields' => ['grade' => 'string'], 'row' => ['id' => 'string', 'name' => 'string'], 'searchable' => ['name'], 'sortable' => ['name', 'created_at']],
        ],
        'enums' => ['CrateGrade' => ['aggregate' => 'Crate', 'backing' => 'string', 'cases' => ['Top' => 'top'], 'transitions' => null]],
        'valueObjects' => [],
        'exceptions' => [],
        'entities' => [
            'Crate' => [
                'aggregate' => 'Crate',
                'state' => ['name' => 'string', 'grade' => 'CrateGrade', 'price' => 'Shared/Money', 'note' => '?string'],
                'behaviours' => ['update' => ['params' => ['name' => 'string', 'note' => '?string'], 'throws' => []]],
                'assertions' => [],
                'table' => ['name' => 'crates', 'model' => 'Crate', 'columns' => ['name' => ['type' => 'string', 'length' => 120]], 'foreignKeys' => [], 'indexes' => [], 'timestamps' => true, 'softDeletes' => false],
            ],
        ],
        'tables' => [],
    ];
}

beforeEach(function () {
    File::deleteDirectory(samplingStructureFilesRoot());
    $this->files = new StructureFiles(samplingStructureFilesRoot());
});

afterEach(fn () => File::deleteDirectory(samplingStructureFilesRoot()));

describe('StructureFiles', function () {
    describe('encode', function () {
        it('writes the canonical form: sections in schema order, keys, lists and methods sorted, cases, fields, state and params as written, transitions in case order, empty maps as objects', function () {
            expect($this->files->encode(samplingStructureManifest()))->toBe(<<<'JSON'
{
    "context": "Shipping",
    "aggregates": {
        "Crate": {
            "children": [
                "Lid"
            ],
            "repository": true
        },
        "Pallet": {
            "children": [],
            "repository": false
        }
    },
    "services": {},
    "applicationServices": {
        "ResolveShipper": {
            "shape": "data",
            "repositories": [
                "Billing/Invoice",
                "Crate"
            ],
            "actor": true,
            "exception": false
        }
    },
    "ports": {},
    "useCases": {
        "ShipCrate": {
            "shape": "command",
            "returns": "void",
            "creates": false,
            "query": false,
            "repositories": [
                "Billing/Invoice",
                "Crate"
            ]
        }
    },
    "enums": {
        "CrateStatus": {
            "aggregate": "Crate",
            "backing": "string",
            "cases": {
                "Open": "open",
                "Sealed": "sealed",
                "Shipped": "shipped"
            },
            "transitions": {
                "Open": [
                    "Sealed",
                    "Shipped"
                ],
                "Sealed": [
                    "Shipped"
                ],
                "Shipped": []
            }
        },
        "WeightUnit": {
            "aggregate": "Crate",
            "backing": "string",
            "cases": {
                "Kilogram": "kg",
                "Gram": "g"
            },
            "transitions": null
        }
    },
    "valueObjects": {
        "Weight": {
            "aggregate": "Crate",
            "fields": {
                "unit": "WeightUnit",
                "amount": "int"
            }
        }
    },
    "exceptions": {
        "CrateSealedException": {
            "kind": "refusal",
            "aggregate": "Crate",
            "useCase": null
        }
    },
    "entities": {
        "Crate": {
            "aggregate": "Crate",
            "state": {
                "weight": "?Weight",
                "status": "CrateStatus"
            },
            "behaviours": {
                "label": {
                    "params": {},
                    "throws": []
                },
                "seal": {
                    "params": {
                        "weight": "Weight",
                        "note": "?string"
                    },
                    "throws": [
                        "CrateSealedException",
                        "Shared/InvalidMoneyException"
                    ]
                }
            },
            "assertions": {
                "assertIsOpen": {
                    "params": {},
                    "throws": [
                        "CrateSealedException"
                    ]
                }
            }
        },
        "Lid": {
            "aggregate": "Crate",
            "state": {},
            "behaviours": {
                "open": {
                    "params": {},
                    "throws": []
                }
            },
            "assertions": {}
        }
    },
    "tables": {}
}

JSON);
        });

        it('writes an enum with no cases and a value object with no fields as empty objects', function () {
            $manifest = [...samplingStructureManifest(),
                'enums' => ['Flag' => ['aggregate' => 'Crate', 'backing' => null, 'cases' => []]],
                'valueObjects' => ['Nothing' => ['aggregate' => 'Crate', 'fields' => []]],
            ];

            expect($this->files->encode($manifest))
                ->toContain('"cases": {}')
                ->toContain('"fields": {}')
                ->and($this->files->problems('Shipping', json_decode($this->files->encode($manifest), true)))->toBe([]);
        });

        it('writes what a piece replaces only while it replaces something', function () {
            $manifest = [...samplingStructureManifest(), 'useCases' => [
                'ShipCrate' => ['shape' => 'plain', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => [], 'replaces' => null],
                'ShipCrateSafely' => ['shape' => 'plain', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => [], 'replaces' => 'ShipCrate'],
            ]];
            $useCases = json_decode($this->files->encode($manifest), true)['useCases'];

            expect($useCases['ShipCrate'])->not->toHaveKey('replaces')
                ->and($useCases['ShipCrateSafely']['replaces'])->toBe('ShipCrate')
                ->and($this->files->problems('Shipping', json_decode($this->files->encode($manifest), true)))->toBe([]);
        });

        it('writes what a domain service replaces, and refuses a replacement that is not a name', function () {
            $manifest = [...samplingStructureManifest(), 'services' => [
                'PackCrate' => ['shape' => 'plain', 'creates' => null, 'repositories' => [], 'replaces' => null],
                'PackCrateTightly' => ['shape' => 'plain', 'creates' => null, 'repositories' => [], 'replaces' => 'PackCrate'],
            ]];
            $services = json_decode($this->files->encode($manifest), true)['services'];

            expect($services['PackCrate'])->not->toHaveKey('replaces')
                ->and($services['PackCrateTightly']['replaces'])->toBe('PackCrate')
                ->and($this->files->problems('Shipping', json_decode($this->files->encode($manifest), true)))->toBe([])
                ->and($this->files->problems('Shipping', [...$manifest, 'services' => ['PackCrateTightly' => [...$manifest['services']['PackCrateTightly'], 'replaces' => 7]]]))->not->toBe([]);
        });
    });

    describe('write and read', function () {
        it('writes one file per context and reads it back', function () {
            $this->files->write(samplingStructureManifest());

            expect($this->files->exists('Shipping'))->toBeTrue()
                ->and($this->files->contexts())->toBe(['Shipping'])
                ->and($this->files->relativePath('Shipping'))->toBe('.kit/structure/Shipping.json')
                ->and($this->files->read('Shipping')['aggregates']['Crate'])->toBe(['children' => ['Lid'], 'repository' => true]);
        });

        it('lists no context when the folder does not exist', function () {
            expect($this->files->contexts())->toBe([]);
        });
    });

    describe('problems', function () {
        it('finds nothing wrong with a manifest it wrote', function () {
            $this->files->write(samplingStructureManifest());

            expect($this->files->problems('Shipping', $this->files->read('Shipping')))->toBe([]);
        });

        it('refuses what is not a JSON object', function () {
            expect($this->files->problems('Shipping', null))->toBe(['is not a JSON object']);
        });

        it('names every fault of a manifest with the wrong shape', function () {
            $document = [
                'context' => 'Billing',
                'extra' => true,
                'aggregates' => ['crate' => ['children' => [], 'repository' => true]],
                'services' => ['Pack' => ['shape' => 'fancy', 'repositories' => []]],
                'ports' => ['Scale' => ['layer' => 'domain', 'adapter' => 7]],
            ];

            expect($this->files->problems('Shipping', $document))->toBe([
                'says "context": "Billing", but the file is named Shipping.json',
                'has an unknown key "extra"',
                'aggregates.crate: a name is StudlyCase',
                'services.Pack: "shape" must be one of creates, data, plain',
                'ports.Scale: "adapter" must be string|null',
                'has no "useCases" object',
                'has no "enums" object',
                'has no "valueObjects" object',
                'has no "entities" object',
            ]);
        });

        it('refuses cases that do not fit the backing, and fields that are not types', function () {
            $document = samplingStructureManifest();
            $document['enums'] = [
                'WeightUnit' => ['aggregate' => 'Crate', 'backing' => 'int', 'cases' => ['Kilogram' => 'kg']],
                'Grade' => ['aggregate' => 'Crate', 'backing' => null, 'cases' => ['Top' => 'top']],
                'Size' => ['aggregate' => 'Crate', 'backing' => 'float', 'cases' => []],
            ];
            $document['valueObjects'] = [
                'Weight' => ['aggregate' => 'Crate', 'fields' => ['amount' => '']],
                'Label' => ['aggregate' => 'Crate', 'fields' => ['text', 'string']],
            ];

            expect($this->files->problems('Shipping', $document))->toBe([
                'enums.WeightUnit: "cases" holds Kilogram, which must be an int',
                'enums.Grade: "cases" holds Top, which must be null, because the enum is not backed',
                'enums.Size: "backing" must be one of string, int, null',
                'valueObjects.Weight: "fields" must be an object of names to a type',
                'valueObjects.Label: "fields" must be an object of names to a type',
            ]);
        });

        it('refuses transitions of the wrong shape, a case left out or unknown, a target that is no case, itself, or named twice', function () {
            $status = fn (mixed $transitions): array => ['aggregate' => 'Crate', 'backing' => null, 'cases' => ['Open' => null, 'Sealed' => null], 'transitions' => $transitions];
            $document = samplingStructureManifest();
            $document['enums'] = [
                'ListStatus' => $status(['Open', 'Sealed']),
                'NamedStatus' => $status(['Open' => 'Sealed', 'Sealed' => []]),
                'LeftStatus' => $status(['Open' => ['Sealed']]),
                'UnknownStatus' => $status(['Open' => ['Sealed'], 'Sealed' => [], 'Lost' => []]),
                'TargetStatus' => $status(['Open' => ['Sealed', 'Lost'], 'Sealed' => []]),
                'LoopStatus' => $status(['Open' => ['Open', 'Sealed', 'Sealed'], 'Sealed' => []]),
            ];

            expect($this->files->problems('Shipping', $document))->toBe([
                'enums.ListStatus: "transitions" must be null, or an object of each case to the list of cases it may become',
                'enums.NamedStatus: "transitions" must be null, or an object of each case to the list of cases it may become',
                'enums.LeftStatus: "transitions" leaves out Sealed — list every case, a final one with []',
                'enums.UnknownStatus: "transitions" lists Lost, which is not one of its cases',
                'enums.TargetStatus: "transitions" lets Open become Lost, which is not one of its cases',
                'enums.LoopStatus: "transitions" lets Open become itself — staying put is no change',
                'enums.LoopStatus: "transitions" names a case Open may become twice',
            ]);
        });

        it('puts an enum or a value object in an aggregate, and in no aggregate in the shared kernel', function () {
            $vocabulary = fn (?string $aggregate): array => [
                'enums' => ['Unit' => ['aggregate' => $aggregate, 'backing' => null, 'cases' => ['Gram' => null]]],
                'valueObjects' => ['Weight' => ['aggregate' => $aggregate, 'fields' => ['grams' => 'int']]],
            ];
            $empty = ['aggregates' => [], 'services' => [], 'ports' => [], 'useCases' => [], 'entities' => []];

            expect($this->files->problems('Shared', ['context' => 'Shared', ...$empty, ...$vocabulary(null)]))->toBe([])
                ->and($this->files->problems('Shared', ['context' => 'Shared', ...$empty, ...$vocabulary('Crate')]))->toBe([
                    'enums.Unit: "aggregate" must be null, because the shared kernel has no aggregates',
                    'valueObjects.Weight: "aggregate" must be null, because the shared kernel has no aggregates',
                ])
                ->and($this->files->problems('Shipping', ['context' => 'Shipping', ...$empty, ...$vocabulary(null)]))->toBe([
                    'enums.Unit: "aggregate" must name the aggregate whose folder holds it',
                    'valueObjects.Weight: "aggregate" must name the aggregate whose folder holds it',
                ]);
        });

        it('reads a manifest written before exceptions, in a project that has none, as designing none and every service as having no exception', function () {
            $document = samplingStructureManifest();
            unset($document['exceptions']);
            $document['services'] = ['PackCrate' => ['shape' => 'plain', 'creates' => null, 'repositories' => []]];
            File::ensureDirectoryExists(samplingStructureFilesRoot().'/.kit/structure');
            File::put(samplingStructureFilesRoot().'/.kit/structure/Shipping.json', (string) json_encode($document));

            $read = $this->files->read('Shipping');

            expect($this->files->problems('Shipping', $document))->toBe([])
                ->and($read['exceptions'])->toBe([])
                ->and($read['services']['PackCrate']['exception'])->toBeFalse()
                ->and($this->files->encode($document))->toContain('"exceptions": {}', '"exception": false');
        });

        it('keeps an exception\'s kind and home together, and the shared kernel to invalid values', function () {
            $exceptions = fn (array $entries): array => ['exceptions' => $entries];
            $empty = ['aggregates' => [], 'services' => [], 'ports' => [], 'useCases' => [], 'enums' => [], 'valueObjects' => [], 'entities' => []];
            $entry = fn (string $kind, ?string $aggregate, ?string $useCase = null): array => ['kind' => $kind, 'aggregate' => $aggregate, 'useCase' => $useCase];

            expect($this->files->problems('Shipping', ['context' => 'Shipping', ...$empty, ...$exceptions([
                'CrateLostException' => $entry('refusal', 'Crate'),
                'CrateWeightException' => $entry('value', 'Crate'),
                'CrateTakenException' => $entry('application', null, 'CreateCrate'),
                'CrateQuotaException' => $entry('application', null),
            ])]))->toBe([])
                ->and($this->files->problems('Shipping', ['context' => 'Shipping', ...$empty, ...$exceptions([
                    'CrateLost' => $entry('refusal', 'Crate'),
                    'CrateGoneException' => $entry('refusal', null),
                    'CrateOddException' => $entry('refusal', 'Crate', 'CreateCrate'),
                    'CrateFullException' => $entry('application', 'Crate'),
                    'CrateOffException' => $entry('missing', 'Crate'),
                ])]))->toBe([
                    'exceptions.CrateLost: a name ends with Exception',
                    'exceptions.CrateGoneException: "aggregate" must name the aggregate whose Exceptions folder holds it',
                    'exceptions.CrateOddException: "useCase" must be null, because only a use case\'s refusal belongs to one',
                    'exceptions.CrateFullException: "aggregate" must be null, because a use case\'s refusal lives in the application',
                    'exceptions.CrateOffException: "kind" must be one of refusal, value, application',
                ])
                ->and($this->files->problems('Shared', ['context' => 'Shared', ...$empty, ...$exceptions([
                    'SpanException' => $entry('value', null),
                    'SpanLostException' => $entry('refusal', null),
                    'SpanOddException' => $entry('value', 'Crate'),
                ])]))->toBe([
                    'exceptions.SpanLostException: the shared kernel holds invalid values only, so "kind" must be value',
                    'exceptions.SpanOddException: "aggregate" and "useCase" must be null, because the shared kernel has neither',
                ]);
        });

        it('refuses methods of the wrong shape, an assertion in the wrong group, and an entity that lists nothing', function () {
            $document = samplingStructureManifest();
            $document['entities'] = [
                'Crate' => ['aggregate' => 'Crate', 'behaviours' => ['Seal' => ['params' => [], 'throws' => []]], 'assertions' => []],
                'Lid' => ['aggregate' => 'Crate', 'behaviours' => ['open' => ['params' => ['a' => ''], 'throws' => []]], 'assertions' => []],
                'Pallet' => ['aggregate' => 'Pallet', 'behaviours' => ['stack' => ['params' => [], 'throws' => 'Nope']], 'assertions' => []],
                'Weight' => ['aggregate' => 'Crate', 'behaviours' => ['assertHeavy' => ['params' => [], 'throws' => []]], 'assertions' => ['heavy' => ['params' => [], 'throws' => []]]],
            ];

            expect($this->files->problems('Shipping', $document))->toBe([
                'entities.Crate: "behaviours" must be an object of camelCase method names, each with "params" (names to a type) and "throws" (a list of exceptions)',
                'entities.Lid: "behaviours" must be an object of camelCase method names, each with "params" (names to a type) and "throws" (a list of exceptions)',
                'entities.Pallet: "behaviours" must be an object of camelCase method names, each with "params" (names to a type) and "throws" (a list of exceptions)',
                'entities.Weight: "aggregate" must name the aggregate whose root or child it is',
                'entities.Weight: "behaviours" holds assertHeavy, which is named like an assertion — list it under "assertions"',
                'entities.Weight: "assertions" holds heavy, whose name must start with assert',
            ]);
        });

        it('reads an entity written before state existed as one with none, and keeps an entity that lists only state', function () {
            $document = samplingStructureManifest();
            $document['entities'] = [
                'Lid' => ['aggregate' => 'Crate', 'behaviours' => ['open' => ['params' => [], 'throws' => []]], 'assertions' => []],
                'Pallet' => ['aggregate' => 'Pallet', 'state' => ['height' => 'int'], 'behaviours' => [], 'assertions' => []],
            ];

            expect($this->files->problems('Shipping', $document))->toBe([])
                ->and(StructureFiles::withDefaults($document)['entities']['Lid']['state'])->toBe([]);
        });

        it('refuses state that names no camelCase property, or the id every entity has', function () {
            $document = samplingStructureManifest();
            $document['entities'] = ['Pallet' => ['aggregate' => 'Pallet', 'state' => ['id' => 'string', 'Height' => 'int', 'depth' => ''], 'behaviours' => [], 'assertions' => []]];

            expect($this->files->problems('Shipping', $document))->toBe(['entities.Pallet: "state" must be an object of names to a type']);

            $document['entities']['Pallet']['state'] = ['id' => 'string', 'Height' => 'int'];

            expect($this->files->problems('Shipping', $document))->toBe([
                'entities.Pallet: "state" holds id, which every entity already has — leave it out',
                'entities.Pallet: the state Height is not a camelCase name',
            ]);
        });

        it('refuses an entity that lists nothing, and any entity in the shared kernel', function () {
            $document = samplingStructureManifest();
            $document['entities'] = ['Pallet' => ['aggregate' => 'Pallet', 'behaviours' => [], 'assertions' => []]];
            $shared = ['context' => 'Shared', 'aggregates' => [], 'services' => [], 'ports' => [], 'useCases' => [], 'enums' => [], 'valueObjects' => [], 'entities' => [
                'Crate' => ['aggregate' => 'Crate', 'behaviours' => ['seal' => ['params' => [], 'throws' => []]], 'assertions' => []],
            ]];

            expect($this->files->problems('Shipping', $document))->toBe(['entities.Pallet: lists no state, no behaviour, no assertion, no description and no table, so leave it out'])
                ->and($this->files->problems('Shared', $shared))->toBe(['entities.Crate: the shared kernel has no entities']);
        });

        it('refuses an unknown key and a missing one inside an entry', function () {
            $document = samplingStructureManifest();
            $document['useCases']['ShipCrate']['colour'] = 'red';
            unset($document['useCases']['ShipCrate']['creates']);

            expect($this->files->problems('Shipping', $document))->toBe([
                'useCases.ShipCrate: has an unknown key "colour"',
                'useCases.ShipCrate: "creates" must be bool',
            ]);
        });
    });

    describe('resources', function () {
        it('writes a resource in the canonical form and reads it back', function () {
            $this->files->writeResource([
                'pages' => ['crates/index' => 'table'],
                'policy' => ['viewAny', 'ship'],
                'actions' => ['Ship' => ['useCases' => ['Shipping/ShipCrate'], 'bulk' => true, 'row' => true]],
                'controller' => ['store' => ['Shipping/CreateCrate'], 'index' => []],
                'model' => 'Crate',
                'resource' => 'Crate',
            ]);

            expect(File::get($this->files->resourcePath('Crate')))->toBe(<<<'JSON'
{
    "resource": "Crate",
    "model": "Crate",
    "controller": {
        "index": [],
        "store": [
            "Shipping/CreateCrate"
        ]
    },
    "actions": {
        "Ship": {
            "row": true,
            "bulk": true,
            "useCases": [
                "Shipping/ShipCrate"
            ]
        }
    },
    "policy": [
        "ship",
        "viewAny"
    ],
    "pages": {
        "crates/index": "table"
    }
}

JSON)
                ->and($this->files->resources())->toBe(['Crate'])
                ->and($this->files->relativeResourcePath('Crate'))->toBe('.kit/structure/http/Crate.json')
                ->and($this->files->resourceProblems('Crate', $this->files->readResource('Crate')))->toBe([]);
        });

        it('writes a resource with no model, no policy and nothing else as empty objects', function () {
            expect($this->files->encodeResource(['resource' => 'Report', 'model' => null, 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => []]))
                ->toContain('"model": null,')
                ->toContain('"controller": {},')
                ->toContain('"policy": null,');
        });

        it('writes the menu only when the manifest says something about it', function () {
            $resource = ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => []];

            expect($this->files->encodeResource($resource))->not->toContain('"menu"')
                ->and($this->files->encodeResource([...$resource, 'menu' => null]))->toContain('"menu": null')
                ->and($this->files->encodeResource([...$resource, 'menu' => ['icon' => 'package', 'title' => 'crates.title']]))->toContain("\"menu\": {\n        \"title\": \"crates.title\",\n        \"icon\": \"package\"\n    }")
                ->and($this->files->resourceProblems('Crate', [...$resource, 'menu' => null]))->toBe([])
                ->and($this->files->resourceProblems('Crate', [...$resource, 'menu' => ['title' => 'crates.title', 'icon' => 'package']]))->toBe([]);
        });

        it('writes the group and the description of a menu entry when it has them', function () {
            $resource = ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => []];
            $menu = ['description' => 'crates.menu_description', 'group' => 'stock', 'icon' => 'package', 'title' => 'crates.title'];

            expect($this->files->encodeResource([...$resource, 'menu' => $menu]))->toContain("\"menu\": {\n        \"title\": \"crates.title\",\n        \"icon\": \"package\",\n        \"group\": \"stock\",\n        \"description\": \"crates.menu_description\"\n    }")
                ->and($this->files->resourceProblems('Crate', [...$resource, 'menu' => $menu]))->toBe([]);
        });

        it('writes the ability a menu entry asks in place of viewAny', function () {
            $resource = ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => []];
            $menu = ['ability' => 'viewAnyInClinic', 'icon' => 'package', 'title' => 'crates.title'];

            expect($this->files->encodeResource([...$resource, 'menu' => $menu]))->toContain("\"menu\": {\n        \"title\": \"crates.title\",\n        \"icon\": \"package\",\n        \"ability\": \"viewAnyInClinic\"\n    }")
                ->and($this->files->resourceProblems('Crate', [...$resource, 'menu' => $menu]))->toBe([]);
        });

        it('refuses a menu that is not a title key and a kebab-case icon', function (mixed $menu) {
            expect($this->files->resourceProblems('Crate', ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => [], 'menu' => $menu]))
                ->toBe(['"menu" must be {"title": "a translation key", "icon": "a kebab-case lucide icon"}, with an optional "group" (the key of a group Navigation.php declares), "description" (a translation key) and "ability" (the policy ability the entry asks, viewAny when left out), or null to keep the list page out of the menu']);
        })->with([
            'no icon' => [['title' => 'crates.title']],
            'a PascalCase icon' => [['title' => 'crates.title', 'icon' => 'Package']],
            'a title that is not a key' => [['title' => 'Crates', 'icon' => 'package']],
            'an extra key' => [['title' => 'crates.title', 'icon' => 'package', 'order' => 1]],
            'a group that is not a key' => [['title' => 'crates.title', 'icon' => 'package', 'group' => 'Stock room']],
            'a description that is not a translation key' => [['title' => 'crates.title', 'icon' => 'package', 'description' => 'Every crate']],
            'an ability that is not a method name' => [['title' => 'crates.title', 'icon' => 'package', 'ability' => 'view-any']],
            'true' => [true],
        ]);

        it('takes a create or an edit form kept in a dialog', function () {
            expect($this->files->resourceProblems('Crate', ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => ['crates/create' => 'form', 'crates/edit' => 'dialog']]))->toBe([]);
        });

        it('refuses a dialog away from its model\'s folder, and one with no model to hold the form of', function () {
            $resource = ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => ['boxes/create' => 'dialog']];

            expect($this->files->resourceProblems('Crate', $resource))->toBe(['pages.boxes/create: a dialog is the create or the edit form, kept at the path its page would have: crates/create or crates/edit'])
                ->and($this->files->resourceProblems('Crate', [...$resource, 'model' => null, 'pages' => ['crates/create' => 'dialog']]))->toBe(['pages.crates/create: a dialog holds the form of a model, so it needs a resource with a model']);
        });

        it('names every fault of a resource with the wrong shape', function () {
            expect($this->files->resourceProblems('Crate', [
                'resource' => 'Box',
                'model' => 'crate',
                'controller' => ['Index' => ['ListCrates']],
                'actions' => ['ship' => [], 'Pack' => ['row' => 'yes', 'bulk' => false, 'useCases' => []]],
                'policy' => ['ViewAny'],
                'pages' => ['Crates/Index' => 'chart', 'crates/show' => 'dialog'],
                'routes' => [],
            ]))->toBe([
                'says "resource": "Box", but the file is named Crate.json',
                'has an unknown key "routes"',
                '"model" must be a StudlyCase model name or null',
                'controller.Index: a method name is camelCase',
                'controller.Index: must list use cases as "Context/UseCase"',
                'actions.ship: a verb is StudlyCase',
                'actions.Pack: must be {"row": bool, "bulk": bool, "useCases": ["Context/UseCase"]}',
                '"policy" must list camelCase abilities, or be null',
                'pages.Crates/Index: a page is its path under resources/js/pages, in kebab case',
                'pages.Crates/Index: must be one of table, grid, form, dialog, page',
                'pages.crates/show: a dialog is the create or the edit form, kept at the path its page would have: crates/create or crates/edit',
            ]);
        });
    });

    describe('descriptions', function () {
        it('writes a description first in its entry and after the context, and leaves out one that is null', function () {
            $manifest = samplingStructureManifest();
            $manifest['description'] = 'Where crates leave the warehouse.';
            $manifest['aggregates']['Crate']['description'] = "A box that ships.\nIt is sealed first.";
            $manifest['aggregates']['Pallet']['description'] = null;
            $manifest['entities']['Lid']['description'] = 'What closes a crate.';
            $decoded = json_decode($this->files->encode($manifest), true);

            expect(array_slice(array_keys($decoded), 0, 2))->toBe(['context', 'description'])
                ->and($decoded['description'])->toBe('Where crates leave the warehouse.')
                ->and($decoded['aggregates']['Crate'])->toBe(['description' => "A box that ships.\nIt is sealed first.", 'children' => ['Lid'], 'repository' => true])
                ->and($decoded['aggregates']['Pallet'])->toBe(['children' => [], 'repository' => false])
                ->and(array_key_first($decoded['entities']['Lid']))->toBe('description')
                ->and($this->files->problems('Shipping', $decoded))->toBe([]);
        });

        it('keeps an entity that says what it is for, though it lists nothing yet', function () {
            $manifest = samplingStructureManifest();
            $manifest['entities']['Lid'] = ['description' => 'What closes a crate.', 'aggregate' => 'Crate', 'state' => [], 'behaviours' => [], 'assertions' => []];

            expect($this->files->problems('Shipping', $manifest))->toBe([]);
        });

        it('refuses a description that is blank, too long or not text', function () {
            $manifest = samplingStructureManifest();
            $manifest['description'] = '   ';
            $manifest['aggregates']['Crate']['description'] = str_repeat('a', StructureFiles::DESCRIPTION_LENGTH + 1);
            $manifest['useCases']['ShipCrate']['description'] = ['Ships'];

            expect($this->files->problems('Shipping', $manifest))->toBe([
                '"description" must be text of at most 1000 characters, or left out',
                'aggregates.Crate: "description" must be text of at most 1000 characters, or null',
                'useCases.ShipCrate: "description" must be text of at most 1000 characters, or null',
            ]);
        });

        it('writes a resource\'s description after its name, and refuses one that is not text', function () {
            $resource = ['resource' => 'Crate', 'model' => 'Crate', 'controller' => [], 'actions' => [], 'policy' => null, 'pages' => []];
            $decoded = json_decode($this->files->encodeResource([...$resource, 'description' => 'The crates desk.']), true);

            expect(array_slice(array_keys($decoded), 0, 2))->toBe(['resource', 'description'])
                ->and($this->files->resourceProblems('Crate', $decoded))->toBe([])
                ->and(array_key_exists('description', json_decode($this->files->encodeResource($resource), true)))->toBeFalse()
                ->and($this->files->resourceProblems('Crate', [...$resource, 'description' => 42]))->toBe(['"description" must be text of at most 1000 characters, or left out']);
        });
    });

    describe('use case keys and CRUD mode', function () {
        it('writes a use case\'s fields and list keys after what it already holds, and the CRUD mode as an object', function () {
            $decoded = json_decode($this->files->encode(samplingCrudManifest()), true);

            expect(array_keys($decoded['useCases']['ListCrates']))->toBe(['shape', 'returns', 'creates', 'query', 'repositories', 'fields', 'row', 'searchable', 'sortable'])
                ->and($decoded['useCases']['ListCrates']['sortable'])->toBe(['created_at', 'name'])
                ->and($decoded['useCases']['ListCrates']['row'])->toBe(['id' => 'string', 'name' => 'string'])
                ->and(array_keys($decoded['useCases']['CreateCrate']))->toBe(['shape', 'returns', 'creates', 'query', 'repositories', 'fields'])
                ->and($decoded['aggregates']['Crate']['crud'])->toBe(['access' => 'signed-in'])
                ->and($this->files->problems('Shipping', $decoded))->toBe([]);
        });

        it('leaves the keys out while the manifest says nothing about them', function () {
            $decoded = json_decode($this->files->encode(samplingStructureManifest()), true);

            expect(array_keys($decoded['useCases']['ShipCrate']))->toBe(['shape', 'returns', 'creates', 'query', 'repositories'])
                ->and(array_keys($decoded['aggregates']['Crate']))->toBe(['children', 'repository']);
        });

        it('refuses fields on a plain use case, list keys on any other, a list default among the filters, and a class named as if a use case had an aggregate', function () {
            $manifest = samplingCrudManifest();
            $manifest['useCases']['DeleteCrate'] = ['shape' => 'plain', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => ['Crate'], 'fields' => []];
            $manifest['useCases']['CreateCrate']['row'] = ['id' => 'string'];
            $manifest['useCases']['CreateCrate']['fields']['grade'] = 'CrateGrade';
            $manifest['useCases']['ListCrates']['fields'] = ['grade' => '?string', 'search' => 'string'];
            $manifest['aggregates']['Crate']['crud'] = ['access' => 'admins'];

            expect($this->files->problems('Shipping', $manifest))->toBe([
                'aggregates.Crate: "crud" must be {"access": "signed-in"}, or left out',
                'useCases.CreateCrate: only a list, which reads through a query port, has "row"',
                'useCases.CreateCrate.fields.grade: a use case belongs to no aggregate, so write CrateGrade as Shipping/Crate/CrateGrade',
                'useCases.ListCrates.fields: search is one of the properties every List Command carries, so leave it out',
                'useCases.DeleteCrate: a plain use case takes no Command, so leave "fields" out',
            ]);
        });

        it('reads back a hand-written list whose filter is no string and whose sort is not a column name, so a sync keeps the file readable', function () {
            $manifest = samplingCrudManifest();
            $manifest['useCases']['ListCrates']['fields'] = ['grade' => '?string'];
            $manifest['useCases']['ListCrates']['sortable'] = ['name.asc'];

            expect($this->files->problems('Shipping', $manifest))->toBe([]);
        });

        it('finds nothing that keeps a plain CRUD aggregate from being built, nor anything for one that is not in CRUD mode', function () {
            $manifest = samplingCrudManifest();

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([])
                ->and(StructureFiles::crudProblems(samplingStructureManifest(), 'Crate'))->toBe([]);
        });

        it('names each business rule, missing piece and property with no start that keeps an aggregate out of CRUD mode', function () {
            $manifest = samplingCrudManifest();
            $manifest['aggregates']['Crate'] = ['children' => ['Lid'], 'repository' => false, 'crud' => ['access' => 'signed-in']];
            $manifest['enums']['CrateStatus'] = ['aggregate' => 'Crate', 'backing' => 'string', 'cases' => ['Open' => 'open', 'Shut' => 'shut'], 'transitions' => ['Open' => ['Shut'], 'Shut' => []]];
            $manifest['entities']['Crate']['state'] = [...$manifest['entities']['Crate']['state'], 'status' => 'CrateStatus', 'weight' => 'int'];
            $manifest['entities']['Crate']['behaviours'] = ['update' => ['params' => [], 'throws' => ['CrateSealedException']], 'seal' => ['params' => [], 'throws' => []]];
            $manifest['entities']['Crate']['assertions'] = ['assertIsOpen' => ['params' => [], 'throws' => []]];
            $manifest['entities']['Crate']['table']['foreignKeys'] = ['shelf_id' => ['table' => 'shelves', 'onDelete' => 'restrict', 'index' => true]];

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([
                'aggregates.Crate.crud: Crate has no repository, which CRUD saves through',
                'aggregates.Crate.crud: Crate holds the child Lid, and CRUD covers an aggregate with no children — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: Crate::update throws, which is a business rule CRUD does not write — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: Crate::seal is a business rule CRUD does not write — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: Crate::assertIsOpen is a business rule CRUD does not write — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: the state status is a status with transitions, a business rule (states.md) — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: the state weight is not on the create form and cannot start as null — add it to CreateCrate\'s fields, or make it nullable',
                'aggregates.Crate.crud: the foreign key shelf_id needs a picker, which CRUD mode does not build yet — write it by hand and leave CRUD mode',
            ]);
        });

        it('names a property no CRUD input holds, and a use case or update that does not line up with the state', function () {
            $manifest = samplingCrudManifest();
            $manifest['valueObjects']['CrateSeal'] = ['aggregate' => 'Crate', 'fields' => ['code' => 'string']];
            $manifest['entities']['Crate']['state'] = [...$manifest['entities']['Crate']['state'], 'tags' => '?array', 'seal' => '?CrateSeal', 'packedOn' => '?Shared/CalendarDate', 'ratio' => '?float'];
            $manifest['entities']['Crate']['behaviours']['update']['params'] = ['name' => 'string', 'weight' => 'int'];
            $manifest['useCases']['CreateCrate']['fields'] = ['name' => 'string', 'grade' => 'Shipping/Crate/CrateGrade', 'price' => 'int'];
            $manifest['useCases']['UpdateCrate'] = ['shape' => 'command', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => ['Crate'], 'fields' => ['name' => 'string']];
            $manifest['useCases']['DeleteCrate'] = ['shape' => 'command', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => ['Crate'], 'fields' => ['id' => 'string']];

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([
                'aggregates.Crate.crud: the state tags is a ?array, which the CRUD form has no input for — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: the state seal is a ?CrateSeal, which the CRUD form has no input for — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: the state ratio is a ?float, which the CRUD form has no input for — write it by hand and leave CRUD mode',
                'aggregates.Crate.crud: Crate::update sets the state it is given, so its weight is a property of the state, of the same type',
                'aggregates.Crate.crud: CreateCrate\'s field price is a property of the state, of the same type',
                'aggregates.Crate.crud: UpdateCrate\'s fields are its id (string) and then Crate::update\'s params, in order',
                'aggregates.Crate.crud: DeleteCrate is a plain use case that deletes the root through CrateRepository',
            ]);
        });

        it('finds nothing that keeps a CRUD aggregate with its Update and Delete use cases from being built', function () {
            $manifest = samplingCrudManifest();
            $manifest['useCases']['UpdateCrate'] = ['shape' => 'command', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => ['Crate'], 'fields' => ['id' => 'string', 'name' => 'string', 'note' => '?string']];
            $manifest['useCases']['DeleteCrate'] = ['shape' => 'plain', 'returns' => 'void', 'creates' => false, 'query' => false, 'repositories' => ['Crate']];

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([]);
        });

        it('names a CRUD list whose row, search, sort or filter does not lead to the state and its table', function () {
            $manifest = samplingCrudManifest();
            $manifest['useCases']['ListCrates'] = [...$manifest['useCases']['ListCrates'], 'fields' => ['note' => 'string'], 'row' => ['id' => 'string', 'name' => 'string', 'weight' => 'int', 'createdAt' => 'string'], 'searchable' => ['name', 'price'], 'sortable' => ['name', 'code']];

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([
                'aggregates.Crate.crud: ListCrates\'s row key weight is a property of the state, of the same type, or createdAt (string)',
                'aggregates.Crate.crud: ListCrates searches price, which is no text column of the root\'s table',
                'aggregates.Crate.crud: ListCrates sorts by created_at, newest first, unless asked otherwise',
                'aggregates.Crate.crud: ListCrates sorts by code, which is no key of its row',
                'aggregates.Crate.crud: ListCrates\'s filter note is a string the list settles into a backed enum the state holds',
            ]);
        });

        it('asks a CRUD list for the row, searchable and sortable it is written from', function () {
            $manifest = samplingCrudManifest();
            unset($manifest['useCases']['ListCrates']['sortable']);

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([
                'aggregates.Crate.crud: ListCrates designs its row, searchable and sortable, which its query and its page are written from',
            ]);
        });

        it('asks for the root\'s table and the create use case\'s fields first', function () {
            $manifest = samplingCrudManifest();
            unset($manifest['entities']['Crate']['table'], $manifest['useCases']['CreateCrate']['fields']);

            expect(StructureFiles::crudProblems($manifest, 'Crate'))->toBe([
                'aggregates.Crate.crud: CRUD builds from the root\'s table, so design entities.Crate.table first',
                'aggregates.Crate.crud: the create form asks for the fields of CreateCrate, so design that use case with its "fields"',
            ]);
        });
    });
});
