<?php

declare(strict_types=1);

use Studeo\Identity\Tests\Support\PackageFiles;

function createPackageFilesTestDir(): string
{
    $tempDir = sys_get_temp_dir().'/identity_pkg_files_'.bin2hex(random_bytes(8));
    mkdir($tempDir, 0777, true);
    mkdir($tempDir.'/vendor/acme', 0777, true);
    mkdir($tempDir.'/Models/Concerns', 0777, true);
    mkdir($tempDir.'/Support', 0777, true);

    file_put_contents($tempDir.'/composer.json', '{}');
    file_put_contents($tempDir.'/vendor/acme/Autoload.php', '<?php');
    file_put_contents($tempDir.'/Models/Role.php', '<?php');
    file_put_contents($tempDir.'/Models/Concerns/HasRoles.php', '<?php');
    file_put_contents($tempDir.'/Support/UserKey.php', '<?php');

    return $tempDir;
}

function cleanPackageFilesTestDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getRealPath());
        } else {
            unlink($item->getRealPath());
        }
    }

    rmdir($dir);
}

it('scans directory returning sorted relative paths and skips vendor', function () {
    $dir = createPackageFilesTestDir();

    try {
        $files = PackageFiles::scan($dir, '*');

        expect($files)->toBe([
            'Models/Concerns/HasRoles.php',
            'Models/Role.php',
            'Support/UserKey.php',
            'composer.json',
        ]);
    } finally {
        cleanPackageFilesTestDir($dir);
    }
});

it('matches across a slash with pathspec such as Models/*.php', function () {
    $dir = createPackageFilesTestDir();

    try {
        $files = PackageFiles::scan($dir, 'Models/*.php');

        expect($files)->toBe([
            'Models/Concerns/HasRoles.php',
            'Models/Role.php',
        ]);
    } finally {
        cleanPackageFilesTestDir($dir);
    }
});

it('falls back to scan when tracked is called on a folder outside git', function () {
    $dir = createPackageFilesTestDir();

    try {
        $files = PackageFiles::tracked('*', $dir);

        expect($files)->toBe([
            'Models/Concerns/HasRoles.php',
            'Models/Role.php',
            'Support/UserKey.php',
            'composer.json',
        ]);
    } finally {
        cleanPackageFilesTestDir($dir);
    }
});

it('returns empty list when tracked is called on a git repository with no matching files', function () {
    $gitRepoDir = sys_get_temp_dir().'/identity_git_repo_'.bin2hex(random_bytes(8));
    mkdir($gitRepoDir, 0777, true);

    try {
        exec('git -C '.escapeshellarg($gitRepoDir).' init 2>/dev/null');
        $files = PackageFiles::tracked('Actions/*.php', $gitRepoDir);
        expect($files)->toBeEmpty();
    } finally {
        cleanPackageFilesTestDir($gitRepoDir);
    }
});

it('throws runtime exception when trackedOrFail is called on an empty folder', function () {
    $emptyDir = sys_get_temp_dir().'/identity_empty_'.bin2hex(random_bytes(8));
    mkdir($emptyDir, 0777, true);

    try {
        expect(fn () => PackageFiles::trackedOrFail('*', $emptyDir))
            ->toThrow(RuntimeException::class, 'no package files found for *');
    } finally {
        cleanPackageFilesTestDir($emptyDir);
    }
});
