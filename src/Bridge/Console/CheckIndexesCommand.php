<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Console;

use Eyrie\Document\Indexes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Used by Symfony, by Laravel and by vendor/bin/eyrie.
 *
 * @experimental the document mapper may change in a minor version
 */
#[AsCommand(name: 'eyrie:indexes:check', description: 'Check that MongoDB has the indexes of the documents')]
final class CheckIndexesCommand extends Command
{
    /**
     * Register it in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Indexes $indexes the command compares the database with the documents of this object
     */
    public function __construct(private readonly Indexes $indexes)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        ['missing' => $missing, 'different' => $different, 'undeclared' => $undeclared] = $this->indexes->check();
        if ([] !== $undeclared) {
            $io->note(['Indexes that no document declares:', ...$undeclared]);
        }
        $missing = array_map(static fn (string $index) => "Missing: $index", $missing);
        $different = array_map(static fn (string $index) => "Different: $index", $different);
        if ([] !== $missing || [] !== $different) {
            $io->writeln([...$missing, ...$different]);
            $io->error(\sprintf('%d difference(s) between the database and the documents%s', \count($missing) + \count($different), [] === $missing ? '' : ': run '.str_replace('check', 'create', (string) $this->getName())));

            return Command::FAILURE;
        }
        $io->success('MongoDB has the indexes of the documents');

        return Command::SUCCESS;
    }
}
