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
#[AsCommand(name: 'eyrie:indexes:create', description: 'Create the missing indexes of the documents in MongoDB')]
final class CreateIndexesCommand extends Command
{
    /**
     * Register it in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Indexes $indexes the command creates the indexes of the documents of this object
     */
    public function __construct(private readonly Indexes $indexes)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $created = $this->indexes->create();
        $io->writeln($created);
        $different = $this->indexes->check()['different'];
        if ([] !== $different) {
            $io->writeln($different);
            $io->error(\sprintf('%d index(es) of the database are not the ones of the documents: Eyrie never removes an index', \count($different)));

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d index(es) created', \count($created)));

        return Command::SUCCESS;
    }
}
