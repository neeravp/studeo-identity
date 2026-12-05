<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Studeo\Identity\Tests\TestCase;

/**
 * A test case whose application keeps its configuration and database folders in a folder of its own,
 * because `vendor:publish` writes to the paths the providers captured at boot.
 */
abstract class InstallTestCase extends TestCase
{
    public string $hostPath = '';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->hostPath = sys_get_temp_dir().'/identity_host_'.bin2hex(random_bytes(8));
        mkdir($this->hostPath.'/config', recursive: true);
        mkdir($this->hostPath.'/database/migrations', recursive: true);

        $app->useConfigPath($this->hostPath.'/config');
        $app->useDatabasePath($this->hostPath.'/database');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();
    }

    public function application(): Application
    {
        return $this->app ?? throw new RuntimeException('The application is not created yet.');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->hostPath !== '' && is_dir($this->hostPath)) {
            $this->removeDirectory($this->hostPath);
        }
    }

    private function removeDirectory(string $path): void
    {
        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            is_dir("{$path}/{$entry}") ? $this->removeDirectory("{$path}/{$entry}") : unlink("{$path}/{$entry}");
        }

        rmdir($path);
    }
}
