<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Command;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\SqlLanguage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Translates every query closure of the application, and reports those that cannot be translated: for CI. */
#[AsCommand(name: 'eyrie:lint', description: 'Check that every query closure can be translated')]
/** @internal */
final class LintCommand extends Command
{
    /** @param list<string> $paths */
    public function __construct(private readonly array $paths)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = new Warmer(new LambdaCompiler(new SqlLanguage(new Postgres()), null), new LambdaCompiler(new MongoLanguage(), null))->warm(array_filter($this->paths, file_exists(...)));
        if ([] !== $result['errors']) {
            $io->error(\sprintf('%d query closure(s) cannot be translated', \count($result['errors'])));
            $io->listing($result['errors']);

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d query closure(s) translated', $result['compiled']));

        return Command::SUCCESS;
    }
}
