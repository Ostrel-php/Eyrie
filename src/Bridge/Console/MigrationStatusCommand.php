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
#[AsCommand(name: 'eyrie:migrations:status', description: 'List the SQL migrations and their state')]
final class MigrationStatusCommand extends Command
{
    /**
     * Register it with Symfony or Laravel, or in an application of the Symfony console, as vendor/bin/eyrie does.
     *
     * @param Migrations $migrations the command lists the state of the migrations of this object
     */
    public function __construct(private readonly Migrations $migrations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $states = $this->migrations->status();
        $io->table(['Migration', 'State'], array_map(null, array_keys($states), array_values($states)));

        return Command::SUCCESS;
    }
}
