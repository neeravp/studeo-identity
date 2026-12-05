<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('satisfies all studeo check rules with an empty baseline', function () {
    $packageRoot = dirname(__DIR__, 2);
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=1G', $packageRoot.'/vendor/bin/check', '--format=json'], $packageRoot);
    $process->setInput('');
    $process->run();

    $output = $process->getOutput();
    $violations = json_decode($output, true);

    expect($violations)->toBeArray()
        ->and($violations)->toBe([])
        ->and($process->getExitCode())->toBe(0);
});
