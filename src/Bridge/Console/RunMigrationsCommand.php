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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Used by Symfony, by Laravel, whose console is built on the one of Symfony, and by vendor/bin/eyrie. */
#[AsCommand(name: 'eyrie:migrations:run', description: 'Run the pending SQL migrations')]
final class RunMigrationsCommand extends Command
{
    /**
     * Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Migrations $migrations the command runs the pending migrations of this object
     */
    public function __construct(private readonly Migrations $migrations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $run = $this->migrations->run(static fn (string $name) => $io->writeln("<info>Run:</info> $name"));
        $io->success([] === $run ? 'No pending migration' : \sprintf('%d migration(s) run', \count($run)));

        return Command::SUCCESS;
    }
}
