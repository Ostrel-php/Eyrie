<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * Compiles the recipe sources into the files of a Flex recipe endpoint
 * (index.json and <vendor>.<package>.<version>.json), in the format Flex
 * reads from custom repositories (ADR 0013).
 *
 * Usage: php recipe/compile.php <output directory>
 */

const REPOSITORY = 'github.com/Ostrel-php/eyrie-recipes';
const BRANCH = 'main';

if (!isset($argv[1])) {
    fwrite(\STDERR, "Usage: php recipe/compile.php <output directory>\n");
    exit(1);
}

$output = rtrim($argv[1], '/');
if (!is_dir($output) && !mkdir($output, 0o777, true)) {
    fwrite(\STDERR, sprintf("Unable to create \"%s\".\n", $output));
    exit(1);
}

$index = [];
foreach (glob(__DIR__.'/*/*/*/manifest.json') ?: [] as $manifestFile) {
    $directory = dirname($manifestFile);
    $version = basename($directory);
    $package = basename(dirname($directory, 2)).'/'.basename(dirname($directory));

    $manifest = json_decode((string) file_get_contents($manifestFile), true, flags: \JSON_THROW_ON_ERROR);

    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }
        $path = substr($file->getPathname(), strlen($directory) + 1);
        if ('manifest.json' === $path) {
            continue;
        }
        $files[$path] = ['contents' => explode("\n", (string) file_get_contents($file->getPathname())), 'executable' => false];
    }
    ksort($files);

    // Identifies the recipe content, so that Flex knows when it changed
    $ref = sha1(json_encode([$manifest, $files], \JSON_THROW_ON_ERROR));

    $recipe = ['manifests' => [$package => ['manifest' => $manifest, 'files' => $files, 'ref' => $ref]]];
    file_put_contents(sprintf('%s/%s.%s.json', $output, str_replace('/', '.', $package), $version), json_encode($recipe, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");

    $index[$package][] = $version;
}

ksort($index);
foreach ($index as &$versions) {
    usort($versions, static fn (string $a, string $b): int => version_compare($a, $b));
}
unset($versions);

file_put_contents($output.'/index.json', json_encode([
    'recipes' => $index,
    'branch' => BRANCH,
    // Declaring the endpoint is the opt-in: no extra "allow-contrib" needed
    'is_contrib' => false,
    '_links' => [
        'repository' => REPOSITORY,
        'origin_template' => '{package}:{version}@'.REPOSITORY.':'.BRANCH,
        'recipe_template' => 'https://api.github.com/repos/Ostrel-php/eyrie-recipes/contents/{package_dotted}.{version}.json',
    ],
], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");

echo sprintf("Compiled %d recipe(s) into %s\n", array_sum(array_map(count(...), $index)), $output);
