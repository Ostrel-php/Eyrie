<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Eyrie\Bridge\Rector\DoctrineEntityRector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Twig\Environment;

/**
 * The commands of `vendor/bin/eyrie-port`.
 *
 * @internal
 */
final class PortCommand extends Command
{
    private const array DESCRIPTIONS = [
        'analyse' => 'Prints what would be converted, and changes nothing',
        'convert' => 'Converts the application from Doctrine to Eyrie',
        'report' => 'Lists what is left to do in the converted code',
    ];

    public function __construct(private readonly string $mode, private readonly string $root)
    {
        parent::__construct($mode);
    }

    protected function configure(): void
    {
        $this->setDescription(self::DESCRIPTIONS[$this->mode] ?? '')
            ->addArgument('paths', InputArgument::IS_ARRAY, 'The directories of the code, the ones of composer.json by default')
            ->addOption('templates', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The directories of the templates of Twig', ['templates']);
        if ('report' !== $this->mode) {
            $this->addOption('database', null, InputOption::VALUE_REQUIRED, 'postgresql, mysql, mariadb or sqlite, read from DATABASE_URL by default')
                ->addOption('recorded', null, InputOption::VALUE_REQUIRED, 'The file written by LazyLoadRecorder', 'var/eyrie-lazy-loads.jsonl');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $paths = $this->paths(self::texts($input->getArgument('paths')));
            $templates = array_values(array_filter(array_map($this->absolute(...), self::texts($input->getOption('templates'))), is_dir(...)));
            $report = 'report' === $this->mode ? $this->report($paths, $templates) : $this->port($io, $input, $paths, $templates);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $this->print($io, $report);

        return self::SUCCESS;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $templates
     */
    private function port(SymfonyStyle $io, InputInterface $input, array $paths, array $templates): Report
    {
        $isConvert = 'convert' === $this->mode;
        if ($isConvert) {
            is_file($this->root.'/vendor/bin/rector') || throw new \RuntimeException('Rector converts the entities: run "composer require --dev rector/rector"');
        }
        $isPostgres = $this->isPostgres(\is_string($input->getOption('database')) ? $input->getOption('database') : null);
        $recorded = \is_string($input->getOption('recorded')) ? $this->absolute($input->getOption('recorded')) : '';
        if ([] !== $templates && !class_exists(Environment::class)) {
            $io->note('Twig is not installed: the templates are not read');
        }

        $files = $this->files($paths, 'php');
        if ($isConvert) {
            $this->checkGit([...$files, ...$this->files($templates, 'twig')]);
        }
        $io->writeln(\sprintf('Reading %d files...', \count($files)));
        $project = new Project(array_map(static fn (string $file) => Source::read($file), $files), Analysis::types($paths, $this->root), $isPostgres, $templates, is_file($recorded) ? $recorded : null);
        $project->convert();
        $report = new Report();
        $entities = [];
        foreach ($project->sources as $path => $source) {
            $original = (string) file_get_contents($path);
            $code = $source->print();
            $isEntity = str_contains($original, 'Doctrine\ORM\Mapping');
            if ($isEntity) {
                $entities[] = $path;
            }
            if ($isConvert && $code !== $original) {
                file_put_contents($path, $code);
            }
            if (!$isConvert) {
                $report->add($path, $code, $isEntity);
            }
        }
        foreach ($project->templates?->converted() ?? [] as $path => $code) {
            if ($isConvert) {
                file_put_contents($path, $code);
            } else {
                $report->add($path, $code);
            }
        }
        if ($isConvert) {
            $this->entities($io, $entities);
            $report = $this->report($paths, $templates);
        } else {
            $report->configuration($this->root);
        }
        foreach ($project->includes->unattached as $relation) {
            $report->left[] = ['', 0, "a recorded lazy load has no query: $relation"];
        }
        foreach ($project->templates->errors ?? [] as $path => $error) {
            $report->left[] = [$path, 1, "this template cannot be read: $error"];
        }

        return $report;
    }

    /** @param list<string> $files */
    private function entities(SymfonyStyle $io, array $files): void
    {
        if ([] === $files) {
            return;
        }
        $io->writeln(\sprintf('Converting the entities of %d files...', \count($files)));
        $config = sys_get_temp_dir().'/eyrie-port-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($config, \sprintf("<?php\n\nreturn Rector\\Config\\RectorConfig::configure()->withPaths(%s)->withRules([\\%s::class])->withImportNames(importShortClasses: false, removeUnusedImports: true);\n", var_export($files, true), DoctrineEntityRector::class));
        try {
            [$code, $lines] = $this->shell([\PHP_BINARY, '-d', 'memory_limit=-1', $this->root.'/vendor/bin/rector', 'process', '--config='.$config, '--clear-cache', '--no-progress-bar', '--no-diffs']);
        } finally {
            unlink($config);
        }
        0 === $code || throw new \RuntimeException("Rector did not convert the entities, and the rest of the application is converted:\n".implode("\n", \array_slice($lines, -20)));
    }

    /** @param list<string> $files the ones to convert */
    private function checkGit(array $files): void
    {
        [$code, $lines] = $this->shell(['git', 'status', '--porcelain', '--untracked-files=no']);
        if (0 !== $code) {
            throw new \RuntimeException('The code is not in a Git repository: "git diff" is how the result is reviewed');
        }
        if ([] !== $lines) {
            throw new \RuntimeException("Some changes are not committed: commit them first, so that \"git diff\" only shows the conversion\n".implode("\n", \array_slice($lines, 0, 10)));
        }
        // the ignored files too: Git keeps nothing of them
        [, $lines] = $this->shell(['git', '-c', 'core.quotePath=false', 'ls-files', '--others']);
        $unknown = array_intersect(array_map(fn (string $line) => $this->root.'/'.$line, $lines), $files);
        if ([] !== $unknown) {
            throw new \RuntimeException("Git does not know some of the files to convert, and they would be lost: commit them first, or give other paths\n".implode("\n", \array_slice($unknown, 0, 10)));
        }
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, list<string>}
     */
    private function shell(array $command): array
    {
        exec('cd '.escapeshellarg($this->root).' && '.implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $lines, $code);

        return [$code, $lines];
    }

    /** SQL compares the texts of a LIKE with their case on PostgreSQL only. */
    private function isPostgres(?string $database): bool
    {
        for ($i = 0, $files = ['.env.local', '.env']; null === $database && $i < 2; ++$i) {
            $env = is_file($this->root.'/'.$files[$i]) ? (string) file_get_contents($this->root.'/'.$files[$i]) : '';
            $given = 0 === $i ? getenv('DATABASE_URL') : false;
            $url = \is_string($given) ? $given : (1 === preg_match('/^\s*DATABASE_URL\s*=\s*["\']?([^"\'\s]+)/m', $env, $m) ? $m[1] : null);
            $database = null === $url ? null : explode(':', $url)[0];
        }

        return match (1 === preg_match('/^(pdo[-_])?(postgres|postgresql|pgsql|mysql|mysqli|mysql2|mariadb|sqlite|sqlite3)$/', (string) $database, $m) ? $m[2] : null) {
            'postgres', 'postgresql', 'pgsql' => true,
            null => throw new \RuntimeException('Which database does the application use? Give --database=postgresql, mysql, mariadb or sqlite'),
            default => false,
        };
    }

    /**
     * @param list<string> $paths
     * @param list<string> $templates
     */
    private function report(array $paths, array $templates): Report
    {
        $report = new Report();
        foreach ([...$this->files($paths, 'php'), ...$this->files($templates, 'twig')] as $path) {
            $report->add($path, (string) file_get_contents($path));
        }
        $report->configuration($this->root);

        return $report;
    }

    private function print(SymfonyStyle $io, Report $report): void
    {
        $file = null;
        foreach ($report->left as [$path, $line, $text]) {
            if ($path !== $file) {
                $io->newLine();
                $io->writeln(\sprintf('<comment>%s</comment>', '' === $path ? 'Elsewhere' : str_replace($this->root.'/', '', $path)));
                $file = $path;
            }
            $io->writeln(\sprintf(' %5s  %s', 0 === $line ? '' : $line, OutputFormatter::escape($text)));
        }
        $io->newLine();
        $io->writeln(\sprintf('%d %s, %d left to handle or to check.', $report->converted, 'analyse' === $this->mode ? 'parts of the code can be converted' : 'parts of the code converted, with the original in a comment', \count($report->left)));
        if ('convert' === $this->mode) {
            $io->writeln('Review "git diff", then run your coding standard, PHPStan and the tests. "eyrie-port report" prints this list again.');
        }
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function paths(array $paths): array
    {
        if ([] === $paths) {
            $composer = json_decode(is_file($this->root.'/composer.json') ? (string) file_get_contents($this->root.'/composer.json') : '', true);
            foreach (['autoload', 'autoload-dev'] as $section) {
                $autoload = \is_array($composer) && \is_array($composer[$section] ?? null) ? $composer[$section]['psr-4'] ?? null : null;
                foreach (\is_array($autoload) ? $autoload : [] as $directories) {
                    array_push($paths, ...self::texts($directories));
                }
            }
        }
        $paths = array_values(array_unique(array_map($this->absolute(...), $paths)));
        foreach ([] === $paths ? [$this->root.'/src'] : $paths as $path) {
            file_exists($path) || throw new \RuntimeException("$path does not exist: run the command from the root of the project, or give the directories of the code");
        }

        return [] === $paths ? [$this->root.'/src'] : $paths;
    }

    private function absolute(string $path): string
    {
        $path = (string) preg_replace('#^(\.(/+|$))+#', '', $path);

        return rtrim(str_starts_with($path, '/') || 1 === preg_match('/^[A-Za-z]:/', $path) ? $path : $this->root.'/'.$path, '/');
    }

    /** @return list<string> */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter((array) $values, is_string(...)));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function files(array $paths, string $extension): array
    {
        $files = [];
        // what the project does not write itself, when its code is at its root
        $isOwn = fn (\SplFileInfo $file) => !\in_array($file->getPathname(), [$this->root.'/vendor', $this->root.'/var', $this->root.'/node_modules'], true);
        foreach ($paths as $path) {
            foreach (is_dir($path) ? new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), $isOwn)) : [new \SplFileInfo($path)] as $file) {
                if ($file instanceof \SplFileInfo && $extension === $file->getExtension()) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);

        return array_values(array_unique($files));
    }
}
