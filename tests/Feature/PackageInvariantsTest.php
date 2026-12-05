<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\ServiceProvider;
use Studeo\Identity\IdentityServiceProvider;
use Studeo\Identity\Tests\Fixtures\Actions\FixtureEmptyReasonAction;
use Studeo\Identity\Tests\Fixtures\Actions\FixtureValidReasonAction;
use Studeo\Identity\Tests\Support\LayerImports;
use Studeo\Identity\Tests\Support\PackageFiles;
use Studeo\Identity\Tests\Support\PublicActionReasons;
use Studeo\Identity\Tests\Support\SiblingPackages;

it('respects architectural layering without circular or prohibited imports', function () {
    $tracked = PackageFiles::trackedOrFail('*.php');
    $files = [];

    foreach ($tracked as $file) {
        if (! file_exists($file) || str_starts_with($file, 'tests/') || str_starts_with($file, 'config/')) {
            continue;
        }

        $files[$file] = (string) file_get_contents($file);
    }

    $violations = LayerImports::check($files);

    expect($violations)->toBeEmpty();

    $invalidFolderViolations = LayerImports::check([
        'InvalidFolder/Probe.php' => '<?php namespace Studeo\Identity\InvalidFolder;',
    ]);

    expect($invalidFolderViolations)->not->toBeEmpty();

    // Preserve today's invariant that Models never imports Models/Concerns
    foreach ($tracked as $file) {
        if (! file_exists($file)) {
            continue;
        }

        if (str_starts_with($file, 'Models/')) {
            $content = (string) file_get_contents($file);
            expect($content)->not->toMatch('/^use\s+Studeo\\\\Identity\\\\Models\\\\Concerns\\\\/m');
        }
    }
});

it('imports nothing from the App namespace and only declared first-party packages that do not depend on Identity', function () {
    $tracked = PackageFiles::trackedOrFail('*.php');
    $violations = [];
    $sources = [];

    foreach ($tracked as $file) {
        if (! file_exists($file) || str_starts_with($file, 'tests/')) {
            continue;
        }

        $content = (string) file_get_contents($file);
        $sources[$file] = $content;

        if (preg_match('/(^|\s)use\s+\\\\?App\\\\/m', $content) || preg_match('/[^a-zA-Z0-9_]\\\\App\\\\/m', $content)) {
            $violations[] = "{$file} imports from App namespace";
        }
    }

    expect([...$violations, ...SiblingPackages::violations($sources, getcwd() ?: '.')])->toBeEmpty();
});

it('refuses a dependency on a package that requires Identity, on a frontend and on an undeclared sibling import', function (array $require, array $installed, string $source, string $expected) {
    $root = sys_get_temp_dir().'/identity-siblings-'.bin2hex(random_bytes(4));

    try {
        mkdir($root.'/vendor', 0777, true);
        file_put_contents($root.'/composer.json', json_encode(['require' => $require]));

        foreach ($installed as $package => $composer) {
            mkdir($root.'/vendor/'.$package, 0777, true);
            file_put_contents($root.'/vendor/'.$package.'/composer.json', json_encode($composer));
        }

        $violations = SiblingPackages::violations(['Support/Probe.php' => $source], $root);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    expect(implode("\n", $violations))->toContain($expected);
})->with([
    'a package that requires Identity' => [['studeo/images' => '*'], ['studeo/images' => ['autoload' => ['psr-4' => ['Studeo\\Images\\' => '']], 'require' => ['studeo/identity' => '*']]], "<?php\n", 'requires studeo/identity'],
    'a frontend' => [['studeo/identity-livewire' => '*'], ['studeo/identity-livewire' => ['autoload' => ['psr-4' => ['Studeo\\IdentityLivewire\\' => '']]]], "<?php\n", 'is a frontend'],
    'an import that no declared package provides' => [['studeo/images' => '*'], ['studeo/images' => ['autoload' => ['psr-4' => ['Studeo\\Images\\' => '']]]], "<?php\n\nuse Studeo\\BladeUi\\Probe;\n", 'imports Studeo\\BladeUi'],
]);

it('allows an import from a declared first-party package that does not depend on Identity', function () {
    $root = sys_get_temp_dir().'/identity-siblings-'.bin2hex(random_bytes(4));

    try {
        mkdir($root.'/vendor/studeo/images', 0777, true);
        file_put_contents($root.'/composer.json', json_encode(['require' => ['studeo/images' => '*']]));
        file_put_contents($root.'/vendor/studeo/images/composer.json', json_encode(['autoload' => ['psr-4' => ['Studeo\\Images\\' => '']], 'require' => ['php' => '^8.4']]));

        $violations = SiblingPackages::violations(['Support/Probe.php' => "<?php\n\nuse Studeo\\Images\\Images;\n"], $root);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    expect($violations)->toBeEmpty();
});

it('contains no local paths private file names or agent instructions in committed files', function () {
    $tracked = PackageFiles::trackedOrFail('*');
    $violations = [];

    $forbidden = [
        '/'.'Users/',
        '/'.'home/',
        'AGENTS'.'.md',
        'CHARTER'.'.md',
        'decisions'.'.md',
        'KNOWN-ISSUES'.'.md',
        'raw'.'run',
        'log'.'show',
        'report'.'check',
    ];

    foreach ($tracked as $file) {
        if (! file_exists($file) || $file === 'tests/Feature/PackageInvariantsTest.php') {
            continue;
        }

        $content = (string) file_get_contents($file);
        foreach ($forbidden as $phrase) {
            if (str_contains($content, $phrase)) {
                $violations[] = "{$file} contains forbidden term [{$phrase}]";
            }
        }
    }

    expect($violations)->toBeEmpty();
});

it('maintains a flat PSR-4 root without nested namespaces', function () {
    $composer = json_decode((string) file_get_contents('composer.json'), true);
    $psr4 = $composer['autoload']['psr-4'] ?? [];

    expect($psr4)->toHaveKey('Studeo\\Identity\\')
        ->and($psr4['Studeo\\Identity\\'])->toBe('');

    $tracked = PackageFiles::trackedOrFail('*.php');
    $violations = [];

    foreach ($tracked as $file) {
        if (! file_exists($file) || str_starts_with($file, 'tests/') || str_starts_with($file, 'database/migrations/') || str_starts_with($file, 'config/')) {
            continue;
        }

        $content = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);/m', $content, $match)) {
            $ns = trim($match[1]);
            if (! str_starts_with($ns, 'Studeo\\Identity')) {
                $violations[] = "{$file} namespace [{$ns}] does not start with Studeo\\Identity";
            }
        }
    }

    expect($violations)->toBeEmpty();
});

it('contains no empty directories and no stub files from the old module template in Controllers Providers resources or routes', function () {
    $stubs = [
        'resources/css/module.css',
        'resources/js/module.js',
        'routes/web.php',
        'Controllers',
        'Providers',
        'resources/views',
    ];

    foreach ($stubs as $stub) {
        expect(file_exists($stub))->toBeFalse("Stub [{$stub}] should not exist");
    }

    $ignored = ['.git', 'vendor', 'node_modules', 'dev', '.ai', '.claude'];
    $emptyDirs = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator('.', RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        if (! $item->isDir()) {
            continue;
        }

        $path = $item->getPathname();
        $skip = false;
        foreach ($ignored as $ignore) {
            if (str_starts_with($path, './'.$ignore) || $path === './'.$ignore) {
                $skip = true;
                break;
            }
        }

        if ($skip) {
            continue;
        }

        $files = array_diff(scandir($path) ?: [], ['.', '..', '.DS_Store']);
        if (empty($files)) {
            $emptyDirs[] = $path;
        }
    }

    expect($emptyDirs)->toBeEmpty();
});

it('publishes package configuration and migrations under identity tags without loading empty route or view files', function () {
    $provider = new IdentityServiceProvider(app());
    $provider->boot();

    $publishes = ServiceProvider::$publishGroups;

    expect($publishes)->toHaveKey('identity-config')
        ->and($publishes)->toHaveKey('identity-migrations');

    $content = (string) file_get_contents('IdentityServiceProvider.php');

    expect(substr_count($content, 'loadRoutesFrom'))->toBe(2)
        ->and($content)->toContain('routes/identity.php')
        ->and($content)->toContain('routes/api.php')
        ->and(file_exists('routes/identity.php'))->toBeTrue()
        ->and(file_exists('routes/api.php'))->toBeTrue()
        ->and((string) file_get_contents('routes/identity.php'))->toContain('Route::')
        ->and((string) file_get_contents('routes/api.php'))->toContain('Route::')
        ->and($content)->not->toContain('loadViewsFrom');
});

it('verifies every PublicAction action has a non-empty reason', function () {
    $actions = PackageFiles::tracked('Actions/*.php');
    $classes = [];

    foreach ($actions as $file) {
        require_once $file;
        $content = (string) file_get_contents($file);
        if (preg_match('/class\s+([a-zA-Z0-9_]+)/', $content, $match)) {
            $class = "Studeo\\Identity\\Actions\\{$match[1]}";
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }
    }

    $invalid = PublicActionReasons::invalidClasses($classes);

    expect($invalid)->toBeEmpty();
});

it('detects invalid PublicAction with empty reason on a fixture action', function () {
    $fixtures = [
        FixtureEmptyReasonAction::class,
        FixtureValidReasonAction::class,
    ];

    $invalid = PublicActionReasons::invalidClasses($fixtures);

    expect($invalid)->toBe([FixtureEmptyReasonAction::class]);
});

it('enforces allowed and forbidden imports for each layer row of the table', function (string $layer, string $allowedImport, string $forbiddenImport) {
    $path = match ($layer) {
        'Models/Concerns' => 'Models/Concerns/Probe.php',
        'Database/Factories' => 'database/factories/Probe.php',
        'Database/Seeders' => 'database/seeders/Probe.php',
        'routes' => 'routes/Probe.php',
        default => "{$layer}/Probe.php",
    };

    $namespace = str_replace('/', '\\', $layer);
    $allowedCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Studeo\\Identity\\{$namespace};\n\nuse Studeo\\Identity\\{$allowedImport};\n";
    $forbiddenCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Studeo\\Identity\\{$namespace};\n\nuse Studeo\\Identity\\{$forbiddenImport};\n";

    $allowedViolations = LayerImports::check([$path => $allowedCode]);
    expect($allowedViolations)->toBeEmpty();

    $forbiddenViolations = LayerImports::check([$path => $forbiddenCode]);
    expect($forbiddenViolations)->not->toBeEmpty();

    if ($layer === 'Models') {
        $actionsCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Studeo\\Identity\\Models;\n\nuse Studeo\\Identity\\Actions\\SomeAction;\n";
        $actionsViolations = LayerImports::check(['Models/Probe.php' => $actionsCode]);
        expect($actionsViolations)->not->toBeEmpty();
    }
})->with([
    'Support' => ['Support', 'Support\\PublicAction', 'Actions\\SomeAction'],
    'Exceptions' => ['Exceptions', 'Support\\PublicAction', 'Actions\\SomeAction'],
    'Events' => ['Events', 'Support\\PublicAction', 'Models\\User'],
    'Rules' => ['Rules', 'Support\\PublicAction', 'Models\\User'],
    'Contracts' => ['Contracts', 'Data\\UserData', 'Models\\User'],
    'Data' => ['Data', 'Contracts\\AuthorContract', 'Models\\User'],
    'Models' => ['Models', 'Database\\Factories\\SomeFactory', 'Models\\Concerns\\HasRoles'],
    'Models/Concerns' => ['Models/Concerns', 'Models\\User', 'Actions\\SomeAction'],
    'Notifications' => ['Notifications', 'Events\\SomeEvent', 'Actions\\SomeAction'],
    'Actions' => ['Actions', 'Models\\User', 'Http\\Requests\\SomeRequest'],
    'Policies' => ['Policies', 'Models\\User', 'Actions\\SomeAction'],
    'Listeners' => ['Listeners', 'Actions\\SomeAction', 'Http\\Requests\\SomeRequest'],
    'Jobs' => ['Jobs', 'Contracts\\AvatarStorage', 'Actions\\SomeAction'],
    'Http/Requests' => ['Http/Requests', 'Rules\\SomeRule', 'Models\\User'],
    'Http/Middleware' => ['Http/Middleware', 'Actions\\SomeAction', 'Contracts\\AuthorContract'],
    'Http/Controllers' => ['Http/Controllers', 'Actions\\SomeAction', 'Policies\\SomePolicy'],
    'Fortify' => ['Fortify', 'Actions\\SomeAction', 'Rules\\SomeRule'],
    'Console' => ['Console', 'Actions\\SomeAction', 'Rules\\SomeRule'],
    'Database/Factories' => ['Database/Factories', 'Models\\User', 'Actions\\SomeAction'],
    'Database/Seeders' => ['Database/Seeders', 'Actions\\SomeAction', 'Http\\Requests\\SomeRequest'],
    'routes' => ['routes', 'Http\\Controllers\\SomeController', 'Actions\\SomeAction'],
]);

it('lets the console layer import exceptions', function () {
    $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Studeo\\Identity\\Console;\n\nuse Studeo\\Identity\\Exceptions\\SomeException;\n";
    $violations = LayerImports::check(['Console/Probe.php' => $code]);

    expect($violations)->toBeEmpty();
});

it('has no circular dependency cycles in the charter layer table', function () {
    expect(LayerImports::detectCycles())->toBeEmpty();
});

it('does not ship or subclass the host user model', function () {
    $trackedModels = PackageFiles::trackedOrFail('Models/*.php');
    $modelFiles = array_values(array_unique(array_merge(glob('Models/*.php') ?: [], $trackedModels)));

    foreach ($modelFiles as $file) {
        if (! file_exists($file)) {
            continue;
        }

        expect(basename($file))->not->toBe('User.php', "Tracked file [{$file}] must not be named User.php");

        require_once $file;
        $content = (string) file_get_contents($file);
        if (preg_match('/class\s+([a-zA-Z0-9_]+)/', $content, $match)) {
            $class = "Studeo\\Identity\\Models\\{$match[1]}";
            if (class_exists($class)) {
                $reflection = new ReflectionClass($class);
                expect($reflection->isSubclassOf(User::class))->toBeFalse("Class [{$class}] must not extend User")
                    ->and($reflection->implementsInterface(Authenticatable::class))->toBeFalse("Class [{$class}] must not implement Authenticatable");
            }
        }
    }

    $trackedMigrations = PackageFiles::trackedOrFail('database/migrations/*.php');
    $migrationFiles = array_values(array_unique(array_merge(glob('database/migrations/*.php') ?: [], $trackedMigrations)));

    foreach ($migrationFiles as $file) {
        if (! file_exists($file)) {
            continue;
        }

        $content = (string) file_get_contents($file);
        expect($content)->not->toMatch('/Schema::create\(\s*[\'"]users[\'"]/', "Migration [{$file}] must not create users table")
            ->and($content)->not->toMatch('/Schema::table\(\s*[\'"]users[\'"]/', "Migration [{$file}] must not alter users table");
    }
});

it('lets nothing outside Http, routes and the provider reference the Http layer', function () {
    $files = [];

    foreach (PackageFiles::trackedOrFail('*.php') as $file) {
        if (! file_exists($file) || str_starts_with($file, 'tests/')) {
            continue;
        }

        $files[$file] = (string) file_get_contents($file);
    }

    expect($files)->toHaveKey('IdentityServiceProvider.php')
        ->and($files)->toHaveKey('routes/identity.php')
        ->and(LayerImports::httpReferences($files))->toBeEmpty();
});

it('finds a reference to the Http layer in every form outside the places that may hold one', function (string $path, string $code) {
    expect(LayerImports::httpReferences([$path => $code]))->not->toBeEmpty();
})->with([
    'use line in an action' => ['Actions/Probe.php', "<?php\n\nuse Studeo\\Identity\\Http\\Requests\\ProbeRequest;\n"],
    'inline name in a support class' => ['Support/Probe.php', "<?php\n\n\$probe = new \\Studeo\\Identity\\Http\\Requests\\ProbeRequest();\n"],
    'name in a string' => ['Support/Probe.php', <<<'PHP'
        <?php

        $probe = 'Studeo\\Identity\\Http\\Requests\\ProbeRequest';
        PHP],
    'group import' => ['Actions/Probe.php', "<?php\n\nuse Studeo\\Identity\\{Http\\Requests\\ProbeRequest, Models\\User};\n"],
    'file at the package root' => ['Probe.php', "<?php\n\nuse Studeo\\Identity\\Http\\Middleware\\ProbeMiddleware;\n"],
    'configuration file' => ['config/probe.php', "<?php\n\nreturn ['class' => 'Studeo\\\\Identity\\\\Http\\\\Controllers\\\\ProbeController'];\n"],
    'comment in a model' => ['Models/Probe.php', "<?php\n\n// see Studeo\\Identity\\Http\\Controllers\\ProbeController\n"],
    'provider names a controller' => ['IdentityServiceProvider.php', "<?php\n\nuse Studeo\\Identity\\Http\\Controllers\\ProbeController;\n"],
    'routes name middleware' => ['routes/identity.php', "<?php\n\nuse Studeo\\Identity\\Http\\Middleware\\ProbeMiddleware;\n"],
]);

it('allows the provider to name middleware, routes to name controllers and Http to name itself', function (string $path, string $code) {
    expect(LayerImports::httpReferences([$path => $code]))->toBeEmpty();
})->with([
    'provider uses middleware' => ['IdentityServiceProvider.php', "<?php\n\nuse Studeo\\Identity\\Http\\Middleware\\ProbeMiddleware;\n"],
    'provider names middleware in a string' => ['IdentityServiceProvider.php', <<<'PHP'
        <?php

        $probe = 'Studeo\\Identity\\Http\\Middleware\\ProbeMiddleware';
        PHP],
    'provider uses the framework kernel' => ['IdentityServiceProvider.php', "<?php\n\nuse Illuminate\\Contracts\\Http\\Kernel;\n"],
    'routes use a controller' => ['routes/identity.php', "<?php\n\nuse Studeo\\Identity\\Http\\Controllers\\ProbeController;\n"],
    'routes use a Fortify controller' => ['routes/identity.php', "<?php\n\nuse Laravel\\Fortify\\Http\\Controllers\\ProbeController;\n"],
    'a controller uses a request' => ['Http/Controllers/Probe.php', "<?php\n\nuse Studeo\\Identity\\Http\\Requests\\ProbeRequest;\n"],
]);
