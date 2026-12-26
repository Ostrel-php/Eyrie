<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * Runs PHPStan on a project, to know the type of its expressions.
 *
 * @internal
 */
final class Analysis
{
    /** The extensions that know the types of the frameworks, used when the project has them. */
    private const array EXTENSIONS = ['phpstan-doctrine', 'phpstan-symfony'];

    /**
     * @param list<string> $paths absolute
     * @param string       $root  the folder of the project, which has its `vendor/`
     *
     * @throws \RuntimeException when PHPStan is not installed, or cannot read the project
     */
    public static function types(array $paths, string $root): Types
    {
        $phpstan = $root.'/vendor/phpstan/phpstan/phpstan.phar';
        is_file($phpstan) || throw new \RuntimeException('PHPStan reads the types of the project: run "composer require --dev phpstan/phpstan"');
        $folder = sys_get_temp_dir().'/eyrie-port-'.bin2hex(random_bytes(6));
        mkdir($folder);
        [$config, $types] = [$folder.'/phpstan.neon', $folder.'/types.json'];
        try {
            file_put_contents($config, self::config($paths, $root, $folder));
            exec(implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, '-d', 'memory_limit=-1', $phpstan, 'analyse', '-c', $config, '--no-progress', '--error-format=raw', '-a', $root.'/vendor/autoload.php'])).' 2>&1', $output);
            if (!is_file($types)) {
                throw new \RuntimeException("PHPStan cannot read the project:\n".implode("\n", \array_slice($output, -20)));
            }
            /** @var array<string, list<array{int, int, list<string>, list<string>, int, list<string>}>> $collected */
            $collected = json_decode((string) file_get_contents($types), true, flags: \JSON_THROW_ON_ERROR);

            return Types::of($collected);
        } finally {
            self::remove($folder);
        }
    }

    /** @param list<string> $paths */
    private static function config(array $paths, string $root, string $folder): string
    {
        $extensions = array_filter(array_map(static fn (string $name) => "$root/vendor/phpstan/$name/extension.neon", self::EXTENSIONS), is_file(...));

        return (string) json_encode([
            'includes' => array_values($extensions),
            'parameters' => ['level' => 0, 'customRulesetUsed' => true, 'paths' => $paths, 'excludePaths' => ['analyse' => array_values(array_filter(["$root/vendor", "$root/var", "$root/node_modules"], is_dir(...)))], 'tmpDir' => $folder],
            'services' => [
                ['class' => TypeCollector::class, 'tags' => ['phpstan.collector']],
                ['class' => TypeRule::class, 'tags' => ['phpstan.rules.rule'], 'arguments' => ['file' => $folder.'/types.json']],
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private static function remove(string $folder): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($folder);
    }
}
