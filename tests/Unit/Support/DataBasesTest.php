<?php

declare(strict_types=1);

use Studeo\Identity\Support\InputData;
use Studeo\Identity\Support\OutputData;

final readonly class DummyInputData extends InputData
{
    public function __construct(
        public string $name,
        public int $age,
    ) {}
}

final readonly class DummyOutputData extends OutputData
{
    public function __construct(
        public string $title,
        public DummyInputData $nested,
    ) {}
}

final readonly class DummyCamelCaseOutputData extends OutputData
{
    public function __construct(
        public string $firstName,
        public string $lastName,
    ) {}
}

it('converts InputData to array and JSON', function () {
    $input = new DummyInputData('Alice', 30);

    expect($input->toArray())->toBe(['name' => 'Alice', 'age' => 30])
        ->and($input->jsonSerialize())->toBe(['name' => 'Alice', 'age' => 30])
        ->and(json_encode($input))->toBe('{"name":"Alice","age":30}');
});

it('converts OutputData to array and JSON handling nested Arrayable objects', function () {
    $input = new DummyInputData('Bob', 25);
    $output = new DummyOutputData('Greeting', $input);

    expect($output->toArray())->toBe([
        'title' => 'Greeting',
        'nested' => ['name' => 'Bob', 'age' => 25],
    ])
        ->and($output->jsonSerialize())->toBe([
            'title' => 'Greeting',
            'nested' => ['name' => 'Bob', 'age' => 25],
        ])
        ->and(json_encode($output))->toBe('{"title":"Greeting","nested":{"name":"Bob","age":25}}');
});

it('maps camel case property names to snake case keys in OutputData output', function () {
    $data = new DummyCamelCaseOutputData('John', 'Doe');

    expect($data->toArray())->toBe([
        'first_name' => 'John',
        'last_name' => 'Doe',
    ])
        ->and($data->jsonSerialize())->toBe([
            'first_name' => 'John',
            'last_name' => 'Doe',
        ])
        ->and(json_encode($data))->toBe('{"first_name":"John","last_name":"Doe"}');
});
