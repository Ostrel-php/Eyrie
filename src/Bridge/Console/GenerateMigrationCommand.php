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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie. */
#[AsCommand(name: 'eyrie:migrations:generate', description: 'Write the SQL migration from the database to the entities')]
final class GenerateMigrationCommand extends Command
{
    /**
     * Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Migrations $migrations the command writes the migrations of this object
     */
    public function __construct(private readonly Migrations $migrations)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'What the migration does, used in the name of its file', 'migration');
        $this->addOption('detect-removed-entities', null, InputOption::VALUE_NONE, 'Also report the tables that Eyrie did not create: by default, only its own ones are known to have lost their entity');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $name = $input->getArgument('name');
        $path = $this->migrations->generate(\is_string($name) ? $name : 'migration', (bool) $input->getOption('detect-removed-entities'));
        if (null === $path) {
            $io->success('The database matches the entities: nothing to migrate');

            return Command::SUCCESS;
        }
        $io->writeln((string) file_get_contents($path));
        $io->success(\sprintf('Written to %s: review it, then run %s', $path, str_replace('generate', 'run', (string) $this->getName())));

        return Command::SUCCESS;
    }
}
