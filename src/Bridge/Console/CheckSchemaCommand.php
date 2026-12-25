<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Console;

use Eyrie\Schema\Migrations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie. */
#[AsCommand(name: 'eyrie:schema:check', description: 'Check that the database matches the entities')]
final class CheckSchemaCommand extends Command
{
    /**
     * Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Migrations $migrations the command compares the database with the entities of this object
     */
    public function __construct(private readonly Migrations $migrations)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('detect-removed-entities', null, InputOption::VALUE_NONE, 'Also fail when a table has no entity');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach ($this->migrations->warnings() as $warning) {
            $io->warning($warning);
        }
        $missing = $this->migrations->check((bool) $input->getOption('detect-removed-entities'));
        if ([] !== $missing) {
            $io->writeln($missing);
            $io->error(\sprintf('%d difference(s) between the database and the entities: generate a migration', \count($missing)));

            return Command::FAILURE;
        }
        $io->success('The database matches the entities');

        return Command::SUCCESS;
    }
}
