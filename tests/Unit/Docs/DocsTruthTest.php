<?php

declare(strict_types=1);
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Studeo\Identity\Exceptions\FortifyGuardMismatchException;
use Studeo\Identity\Exceptions\FortifyMiddlewareGroupMissingException;
use Studeo\Identity\Exceptions\TwoFactorConfirmationRequiredException;
use Studeo\Identity\Screens;
use Studeo\Identity\Support\FrontendCatalogue;
use Studeo\Identity\Tests\Support\PackageFiles;

/**
 * @return list<list<string>>
 */
function docsTruthRegion(string $name): array
{
    $specPath = dirname(__DIR__, 3).'/SPEC.md';
    $content = file_get_contents($specPath);
    if ($content === false) {
        throw new RuntimeException('Could not read SPEC.md');
    }

    $lines = explode("\n", $content);
    $openMarker = "<!-- generated:{$name} -->";
    $closeMarker = "<!-- /generated:{$name} -->";

    $openIndex = null;
    $closeIndex = null;

    foreach ($lines as $index => $line) {
        $trimmedLine = trim($line, "\r");
        if ($trimmedLine === $openMarker) {
            $openIndex = $index;
        } elseif ($trimmedLine === $closeMarker) {
            $closeIndex = $index;
            break;
        }
    }

    if ($openIndex === null || $closeIndex === null || $closeIndex < $openIndex) {
        throw new RuntimeException("Region {$name} marker missing in SPEC.md");
    }

    $between = array_slice($lines, $openIndex + 1, $closeIndex - $openIndex - 1);
    $rows = [];

    foreach ($between as $rawLine) {
        $line = trim($rawLine, "\r\n");
        if (! str_starts_with(trim($line), '|')) {
            continue;
        }

        $trimmed = trim($line);
        if (str_starts_with($trimmed, '|')) {
            $trimmed = substr($trimmed, 1);
        }
        if (str_ends_with($trimmed, '|') && ! str_ends_with($trimmed, '\|')) {
            $trimmed = substr($trimmed, 0, -1);
        }

        $rawCells = preg_split('/(?<!\\\\)\|/', $trimmed);
        if ($rawCells === false) {
            continue;
        }

        $cells = [];
        foreach ($rawCells as $rawCell) {
            $cell = trim($rawCell);
            if (str_starts_with($cell, '`') && str_ends_with($cell, '`') && strlen($cell) >= 2) {
                $cell = substr($cell, 1, -1);
            }
            $cell = str_replace('\|', '|', $cell);
            $cells[] = $cell;
        }

        $isSeparator = count($cells) > 0;
        foreach ($cells as $cell) {
            if (trim($cell, '-:') !== '') {
                $isSeparator = false;
                break;
            }
        }
        if ($isSeparator) {
            continue;
        }

        $rows[] = $cells;
    }

    return $rows;
}

function docsTruthFormatDefault(mixed $value): string
{
    if ($value === null) {
        return 'null';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    if (is_string($value)) {
        return "'{$value}'";
    }
    if (is_array($value)) {
        $elements = array_map(docsTruthFormatDefault(...), $value);

        return '['.implode(', ', $elements).']';
    }

    return (string) $value;
}

/**
 * @param  array<string, mixed>  $array
 * @return list<list<string>>
 */
function docsTruthWalkConfig(array $array, string $prefix = ''): array
{
    $rows = [];
    foreach ($array as $key => $value) {
        $dottedKey = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
        if (is_array($value) && $value !== [] && ! array_is_list($value)) {
            foreach (docsTruthWalkConfig($value, $dottedKey) as $childRow) {
                $rows[] = $childRow;
            }
        } else {
            $rows[] = [
                $dottedKey,
                get_debug_type($value),
                docsTruthFormatDefault($value),
            ];
        }
    }

    return $rows;
}

/**
 * @return list<list<string>>
 */
function docsTruthConfigFacts(): array
{
    $config = require dirname(__DIR__, 3).'/config/identity.php';
    assert(is_array($config));

    /** @var array<string, mixed> $config */
    return docsTruthWalkConfig($config);
}

/**
 * @return list<list<string>>
 */
function docsTruthEventFacts(): array
{
    $repoRoot = dirname(__DIR__, 3);
    $files = glob($repoRoot.'/Events/*.php') ?: [];
    sort($files);

    $rows = [];
    foreach ($files as $file) {
        $className = basename($file, '.php');
        /** @var class-string $fqcn */
        $fqcn = 'Studeo\\Identity\\Events\\'.$className;
        $reflection = new ReflectionClass($fqcn);
        $constructor = $reflection->getConstructor();
        $parameters = $constructor?->getParameters() ?? [];

        if ($parameters === []) {
            $properties = 'none';
        } else {
            $parts = [];
            foreach ($parameters as $parameter) {
                $type = $parameter->getType() !== null ? (string) $parameter->getType() : '';
                $parts[] = '$'.$parameter->getName().': '.$type;
            }
            $properties = implode(', ', $parts);
        }

        $rows[] = [$fqcn, $properties];
    }

    return $rows;
}

it('names the paths of the routes that answer JSON with the API prefix in the prose of SPEC, and the two signed links of an email change without it', function () {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/SPEC.md');
    $prose = (string) preg_replace('/<!-- generated:.*?<!-- \/generated:[a-z-]+ -->/s', '', $text);
    $prose = (string) preg_replace('/### 4\.10 Screens a Frontend Provides.*?(?=\n---\n)/s', '', $prose);

    preg_match_all('#(?<![A-Za-z0-9_/])/identity/[A-Za-z0-9_/{}.-]*#', $prose, $found);
    $old = array_values(array_unique(array_filter($found[0], fn (string $path): bool => ! str_starts_with($path, '/identity/email-change/{change}/'))));
    sort($old);

    expect($old)->toBe([]);
});

it('lists the screens of the contract in SPEC exactly as the class Screens gives them', function (): void {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/SPEC.md');
    $section = substr($text, (int) strpos($text, '### 4.10 Screens a Frontend Provides'));
    preg_match_all('/^\| `([a-z.-]+)` \| `([a-z.-]+)` \| `([^`]+)` \| ([^|]*) \| ([^|]*) \|$/m', $section, $rows, PREG_SET_ORDER);

    $documented = [];

    foreach ($rows as $row) {
        $requires = array_values(array_filter(array_map('trim', explode(',', $row[4]))));
        preg_match_all('/`([a-z]+)=([a-z.-]+)`/', $row[5], $pairs, PREG_SET_ORDER);
        $then = [];

        foreach ($pairs as $pair) {
            $then[$pair[1]] = $pair[2];
        }

        $documented[$row[1]] = ['name' => $row[2], 'path' => $row[3], 'requires' => $requires, 'then' => $then];
    }

    expect($documented)->toBe(Screens::all());
});

it('names in API.md the public rule sets and no other class of Rules', function (): void {
    $api = (string) file_get_contents(dirname(__DIR__, 3).'/API.md');
    $section = substr($api, (int) strpos($api, '## 11. Rules'));
    $public = ['EmailRules', 'PasswordRules', 'ProfileRules', 'RoleRules', 'UsernameRules'];
    $found = [];

    foreach (glob(dirname(__DIR__, 3).'/Rules/*.php') ?: [] as $file) {
        $short = basename($file, '.php');

        if (str_contains($section, "`{$short}::")) {
            $found[] = $short;
        }
    }

    sort($found);

    expect($found)->toBe($public)
        ->and(str_contains($api, 'NewAccountRules'))->toBeFalse()
        ->and(str_contains($api, 'UserListRules'))->toBeFalse();
});

it('lists in the config-keys region exactly the keys of the configuration file with their type and default', function (): void {
    expect(docsTruthRegion('config-keys'))->toBe([['Config Key', 'Type', 'Default'], ...docsTruthConfigFacts()]);
});

it('lists in the events region exactly the event classes of Events/ with the parameters of their constructors', function (): void {
    expect(docsTruthRegion('events'))->toBe([['Event', 'Constructor properties'], ...docsTruthEventFacts()]);
});

it('names only event classes that exist in the public documents', function (): void {
    $repoRoot = dirname(__DIR__, 3);
    $docs = ['SPEC.md', 'README.md', 'API.md'];
    $names = [];

    foreach ($docs as $doc) {
        $path = $repoRoot.'/'.$doc;
        if (is_file($path)) {
            $content = file_get_contents($path);
            if ($content !== false && preg_match_all('/Studeo\\\\Identity\\\\Events\\\\[A-Za-z]+/', $content, $matches)) {
                foreach ($matches[0] as $match) {
                    $names[] = $match;
                }
            }
        }
    }

    expect($names)->not->toBeEmpty();

    $nonexistent = [];
    foreach ($names as $name) {
        if (! class_exists($name)) {
            $nonexistent[] = $name;
        }
    }

    expect(array_values(array_unique($nonexistent)))->toBe([]);
});

/**
 * @return list<list<string>>
 */
function docsTruthRouteFacts(): array
{
    /** @var array<int, Route> $routes */
    $routes = app('router')->getRoutes()->getRoutes();

    $rows = [];
    foreach ($routes as $route) {
        $name = $route->getName() ?? '';
        if (str_starts_with($name, 'workbench.')) {
            continue;
        }

        $methods = array_values(array_filter($route->methods(), fn (string $method): bool => $method !== 'HEAD'));
        $method = implode('|', $methods);
        $path = '/'.ltrim($route->uri(), '/');

        $rows[] = [$method, $path, $name];
    }

    usort($rows, fn (array $a, array $b): int => strcmp($a[2], $b[2]));

    return $rows;
}

/**
 * @return list<list<string>>
 */
function docsTruthRouteHeadings(): array
{
    $specPath = dirname(__DIR__, 3).'/SPEC.md';
    $content = file_get_contents($specPath);
    if ($content === false) {
        throw new RuntimeException('Could not read SPEC.md');
    }

    $lines = explode("\n", $content);
    $inSection4 = false;
    $rows = [];
    $currentMethod = null;
    $currentPath = null;

    foreach ($lines as $line) {
        $trimmed = trim($line, "\r");
        if ($trimmed === '## 4. Routes and Endpoints') {
            $inSection4 = true;

            continue;
        }
        if ($inSection4 && $trimmed === '## 5. Events') {
            break;
        }
        if (! $inSection4) {
            continue;
        }

        if (preg_match('/^#### `([A-Z|]+) (\/[^`]*)`/', $trimmed, $headingMatches)) {
            $currentMethod = $headingMatches[1];
            $currentPath = $headingMatches[2];

            continue;
        }

        if (str_starts_with($trimmed, '#')) {
            $currentMethod = null;
            $currentPath = null;

            continue;
        }

        if ($currentMethod !== null && $currentPath !== null && preg_match('/^- \*\*Route Name\*\*:\s*`([^`]*)`/', $trimmed, $nameMatches)) {
            $rows[] = [$currentMethod, $currentPath, $nameMatches[1]];
            $currentMethod = null;
            $currentPath = null;
        }
    }

    usort($rows, fn (array $a, array $b): int => strcmp($a[2], $b[2]));

    return $rows;
}

it('lists in the routes region exactly the routes of the application with their methods, paths and names', function (): void {
    expect(docsTruthRegion('routes'))->toBe([['Method', 'Path', 'Route Name'], ...docsTruthRouteFacts()]);
});

it('documents every route of the application in section 4 with the same method, path and route name', function (): void {
    $headings = docsTruthRouteHeadings();

    expect($headings)->not->toBeEmpty();
    expect($headings)->toBe(docsTruthRouteFacts());
});

/**
 * @return array{license: string, require: array<string, string>, scripts: array<string, mixed>}
 */
function docsTruthComposer(): array
{
    /** @var array{license: string, require: array<string, string>, scripts: array<string, mixed>} $composer */
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    return $composer;
}

it('ships a LICENSE whose first line names the license of composer.json', function (): void {
    $names = ['MIT' => 'MIT License'];
    $first = strtok((string) file_get_contents(dirname(__DIR__, 3).'/LICENSE'), "\n");

    expect($names)->toHaveKey(docsTruthComposer()['license'])
        ->and($first)->toBe($names[docsTruthComposer()['license']]);
});

it('names in CONTRIBUTING only Composer scripts that composer.json defines', function (): void {
    preg_match_all('/composer (?:run )?([a-z][a-z:-]*)/', (string) file_get_contents(dirname(__DIR__, 3).'/CONTRIBUTING.md'), $matches);
    $named = array_values(array_diff(array_unique($matches[1]), ['install']));

    expect($named)->not->toBeEmpty()
        ->and(array_diff($named, array_keys(docsTruthComposer()['scripts'])))->toBe([]);
});

it('keeps a CHANGELOG with an unreleased section, as the other packages do', function (): void {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/CHANGELOG.md');

    expect($text)->toStartWith("# Changelog\n")->toContain("\n## [Unreleased]\n");
});

it('tells in SECURITY that vulnerabilities are reported privately', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 3).'/SECURITY.md'))->toContain('private vulnerability reporting');
});

function docsTruthWorkflow(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/.github/workflows/tests.yml');
}

it('publishes in the CI workflow the ports of the test configuration files', function (): void {
    $root = dirname(__DIR__, 3);

    foreach (['phpunit.xml.dist', 'phpunit.mysql.xml.dist'] as $file) {
        $configuration = simplexml_load_file("{$root}/{$file}");
        $ports = $configuration === false ? [] : ($configuration->xpath('//env[@name="DB_PORT"]/@value') ?: []);

        expect($ports)->toHaveCount(1);
        $port = (string) ($ports[0] ?? '');
        expect(docsTruthWorkflow())->toContain("- '{$port}:{$port}'");
    }
});

it('runs in the CI workflow both test configuration files and every other check of the package', function (): void {
    expect(docsTruthWorkflow())
        ->toContain('run: vendor/bin/pest'."\n")
        ->toContain('run: vendor/bin/pest -c phpunit.mysql.xml.dist')
        ->toContain('run: vendor/bin/pint --test')
        ->toContain('run: vendor/bin/phpstan analyse')
        ->toContain('run: vendor/bin/check');
});

it('tests in the CI workflow on the PHP versions the package supports', function (): void {
    $composer = docsTruthComposer();

    expect($composer['require']['php'])->toBe('^8.4')
        ->and(docsTruthWorkflow())->toContain("php: ['8.4', '8.5']");
});

it('sends security reports from the issue configuration to the private route', function (): void {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/.github/ISSUE_TEMPLATE/config.yml');

    expect($text)->toContain('blank_issues_enabled: false')->toContain('/security/advisories/new');
});

/**
 * The text of API.md outside the generated regions, which `docs check` keeps true.
 */
function docsTruthApi(): string
{
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/API.md');

    return (string) preg_replace('/<!-- generated:([a-z0-9-]+) -->.*?<!-- \/generated:\1 -->/s', '', $text);
}

it('names every Action once in the prose of the Action section of API, outside the generated regions', function (): void {
    $actions = array_map(fn (string $file): string => basename($file, '.php'), PackageFiles::tracked('Actions/*.php'));
    $prose = (string) strstr((string) strstr(docsTruthApi(), '## 2. Actions'), '## 3. ', true);

    expect($actions)->not->toBeEmpty()->and($prose)->not->toBe('');

    foreach ($actions as $action) {
        expect(substr_count($prose, "`{$action}`"))->toBe(1, "Action {$action} must be named once in the prose of API.md");
    }
});

it('names every model and policy in API', function (): void {
    $classes = array_map(fn (string $file): string => basename($file, '.php'), [...PackageFiles::tracked('Models/*.php'), ...PackageFiles::tracked('Policies/*.php')]);
    $text = docsTruthApi();

    expect($classes)->not->toBeEmpty();

    foreach ($classes as $class) {
        expect($text)->toContain("`{$class}`");
    }
});

it('names in API only classes that exist', function (): void {
    preg_match_all('/`([A-Z][A-Za-z]*(?:Action|Exception|Input|Data|Policy|Contract|Seeder|Command|Registry|Catalogue|Bypass|Role|Profile|Change|Ability|Delegation|Reservation|Key|Tables))`/', docsTruthApi(), $matches);
    $existing = array_map(fn (string $file): string => basename($file, '.php'), PackageFiles::tracked('*.php'));

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($matches[1]), $existing, ['AuthorizationException', 'ValidationException'])))->toBe([]);
});

function docsTruthDesign(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/DESIGN.md');
}

it('keeps in DESIGN the four sections in order and one reason under every numbered principle', function (): void {
    $text = docsTruthDesign();
    preg_match_all('/^## (.+)$/m', $text, $sections);
    $principles = (string) strstr((string) strstr($text, "\n## Principles\n"), "\n## Choices", true);
    preg_match_all('/^### (\d+)\. /m', $principles, $numbers);
    $blocks = array_slice(preg_split('/^### /m', $principles) ?: [], 1);

    expect($sections[1])->toBe(['What Identity is for', 'Principles', 'Choices and the reasons', 'Non-goals'])
        ->and($numbers[1])->not->toBeEmpty()
        ->and(array_map('intval', $numbers[1]))->toBe(range(1, count($numbers[1])));

    foreach ($blocks as $block) {
        expect(substr_count($block, "\n*Why:* "))->toBe(1, 'A principle needs exactly one reason: '.strtok($block, "\n"));
    }
});

it('writes no digit in the prose of DESIGN apart from the numbers of the headings', function (): void {
    $prose = (string) preg_replace('/^#+ .*$/m', '', docsTruthDesign());

    expect($prose)->not->toMatch('/\d/');
});

it('links in DESIGN only to documents that the package tracks', function (): void {
    preg_match_all('/\]\(([^)#]+)\)/', docsTruthDesign(), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_diff($matches[1], PackageFiles::tracked('*.md'))))->toBe([]);
});

/**
 * The text of README.md outside the generated regions, which `docs check` keeps true.
 */
function docsTruthReadme(): string
{
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/README.md');

    return (string) preg_replace('/<!-- generated:([a-z0-9-]+) -->.*?<!-- \/generated:\1 -->/s', '', $text);
}

function docsTruthReadmeSection(string $heading): string
{
    $start = (string) strstr(docsTruthReadme(), "\n## {$heading}\n");

    return (string) strstr(substr($start, 1), "\n## ", true);
}

it('names in README every setting that the provider refuses to boot without', function (): void {
    $section = docsTruthReadmeSection('Settings Identity insists on');
    $keys = [];

    foreach ([FortifyGuardMismatchException::class, FortifyMiddlewareGroupMissingException::class] as $exception) {
        preg_match_all('/\bfortify\.[a-z_]+/', (new $exception)->getMessage(), $matches);
        array_push($keys, ...$matches[0]);
    }

    expect($section)->not->toBe('')
        ->and($keys)->toBe(['fortify.guard', 'fortify.middleware'])
        ->and((new TwoFactorConfirmationRequiredException)->getMessage())->toContain('confirm option')
        ->and($section)->toContain('`database` session driver')->toContain('`confirm` option');

    foreach ($keys as $key) {
        expect($section)->toContain("`{$key}`");
    }
});

it('names in README only publish tags that a service provider publishes', function (): void {
    preg_match_all('/--tag=([a-z-]+)/', docsTruthReadme(), $matches);
    $missing = array_values(array_filter(array_unique($matches[1]), fn (string $tag): bool => ServiceProvider::pathsToPublish(null, $tag) === []));

    expect($matches[1])->not->toBeEmpty()->and($missing)->toBe([]);
});

it('names in README only Artisan commands that exist', function (): void {
    preg_match_all('/php artisan ([a-z][a-z:-]*)/', docsTruthReadme(), $matches);
    $missing = array_values(array_diff(array_unique($matches[1]), array_keys(Artisan::all())));

    expect($matches[1])->not->toBeEmpty()->and($missing)->toBe([]);
});

it('names in README only classes, traits and routes that exist', function (): void {
    $text = docsTruthReadme();
    preg_match_all('/^use ([A-Za-z\\\\]+);$/m', $text, $uses);
    preg_match_all('/`([A-Z][A-Za-z]*(?:Seeder|Registry|Contract|Data))(?:::[a-z][A-Za-z]*)?`/', $text, $names);
    preg_match_all('/`(?:GET|POST|PUT|PATCH|DELETE) (\/[^`]+)`/', $text, $paths);
    $classes = array_map(fn (string $file): string => basename($file, '.php'), PackageFiles::tracked('*.php'));
    $uris = array_map(fn (Route $route): string => '/'.$route->uri(), app('router')->getRoutes()->getRoutes());
    $unknown = array_values(array_filter($uses[1], fn (string $class): bool => ! class_exists($class) && ! trait_exists($class) && ! interface_exists($class)));

    expect($uses[1])->not->toBeEmpty()
        ->and($names[1])->not->toBeEmpty()
        ->and($paths[1])->not->toBeEmpty()
        ->and($unknown)->toBe([])
        ->and(array_values(array_diff(array_unique($names[1]), $classes)))->toBe([])
        ->and(array_values(array_diff($paths[1], $uris)))->toBe([]);
});

/**
 * The Installation section of README, split into the part that uses the install command and the part that does it by hand.
 *
 * @return array{0: string, 1: string}
 */
function docsTruthReadmeInstallation(): array
{
    $parts = explode("\n### Manual Installation\n", docsTruthReadmeSection('Installation'), 2);

    return [$parts[0], $parts[1] ?? ''];
}

/**
 * @param  list<string>  $steps
 */
function docsTruthStepsAreInOrder(string $text, array $steps): bool
{
    $positions = array_map(fn (string $step): int|false => strpos($text, $step), $steps);

    return ! in_array(false, $positions, true) && $positions === collect($positions)->sort()->values()->all();
}

it('orders the installation of README as the installation works', function (): void {
    [$command] = docsTruthReadmeInstallation();

    expect(docsTruthStepsAreInOrder($command, ['composer require studeo/identity', 'php artisan identity:install', 'php artisan identity:admin']))->toBeTrue()
        ->and($command)->toContain('`production` environment');
});

it('orders the manual installation of README as the installation by hand works', function (): void {
    [, $manual] = docsTruthReadmeInstallation();

    expect($manual)->not->toBe('')
        ->and(docsTruthStepsAreInOrder($manual, ['vendor:publish --tag=fortify-config', 'vendor:publish --tag=fortify-migrations', 'php artisan migrate']))->toBeTrue();
});

it('names in README every option of the install command and every value of its frontend option', function (): void {
    $commands = Artisan::all();
    $own = array_values(array_diff(
        array_keys($commands['identity:install']->getDefinition()->getOptions()),
        array_keys($commands['env']->getDefinition()->getOptions()),
    ));
    [$command] = docsTruthReadmeInstallation();

    expect($own)->toBe(['force', 'frontend']);

    foreach ($own as $option) {
        expect($command)->toContain("--{$option}");
    }

    foreach (['none', ...array_map(fn ($frontend): string => $frontend->key, (new FrontendCatalogue)->all())] as $value) {
        expect($command)->toContain("--frontend={$value}");
    }
});

it('names in README the package of every frontend of the install command and no other frontend package', function (): void {
    preg_match_all('#studeo/identity-[a-z-]+#', docsTruthReadme(), $matches);
    $named = array_values(array_unique($matches[0]));
    $held = array_map(fn ($frontend): string => $frontend->package, (new FrontendCatalogue)->all());

    sort($named);
    sort($held);

    expect($held)->not->toBeEmpty()->and($named)->toBe($held);
});

it('links in README only to files that the package tracks', function (): void {
    preg_match_all('/\]\(([^)#]+)\)/', docsTruthReadme(), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_diff($matches[1], PackageFiles::tracked('*'))))->toBe([]);
});
