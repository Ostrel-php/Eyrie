<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

$header = <<<'HEADER'
    This Source Code Form is subject to the terms of the Mozilla Public
    License, v. 2.0. If a copy of the MPL was not distributed with this
    file, You can obtain one at https://mozilla.org/MPL/2.0/.
    HEADER;

$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/app', __DIR__.'/public', __DIR__.'/bench', __DIR__.'/recipe'])
    // PHP 8.5 and 8.6 syntax: this check runs on PHP 8.4, which cannot parse them
    // the configuration of Laravel becomes a file of the application: it has no license header
    ->notPath(['Php85', 'Php86', 'doctrine/vendor', '#^shop/(eyrie|doctrine)/(?!src/)#', 'Bridge/Laravel/config/eyrie.php', 'Bridge/Doctrine/Fixtures/project', 'Bridge/Doctrine/Fixtures/traps'])
    ->append([__FILE__, __DIR__.'/bin/eyrie', __DIR__.'/bin/eyrie-port']);

return (new PhpCsFixer\Config())
    // The code is PHP 8.4 syntax; CI runs this check on PHP 8.4
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'header_comment' => [
            'header' => $header,
            'comment_type' => 'comment',
            'location' => 'after_open',
            'separate' => 'both',
        ],
    ])
    ->setFinder($finder);
