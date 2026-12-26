<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * What the port converted, and what it leaves to the developer.
 *
 * @internal
 */
final class Report
{
    /** What to do with the classes of Doctrine that stay, by the start of their name. */
    private const array ADVICES = [
        'Doctrine\ORM\Mapping\\' => 'no equivalent, see "What is left to do" in the guide',
        'Doctrine\ORM\Event' => self::LISTENER,
        'Doctrine\ORM\Events' => self::LISTENER,
        'Doctrine\Common\EventSubscriber' => self::LISTENER,
        'Doctrine\Bundle\DoctrineBundle\Attribute\\' => self::LISTENER,
        'Doctrine\DBAL\Types\\' => 'a type of a column: see the value objects',
        'Doctrine\DBAL\Exception' => 'the errors of the database are a \PDOException, whose errorInfo tells them apart',
        'Doctrine\ORM\NonUniqueResultException' => 'first() does not throw it',
        'Doctrine\Bundle\FixturesBundle\\' => 'the fixtures need an entity manager to run',
        'Doctrine\Common\DataFixtures\\' => 'the fixtures need an entity manager to run',
        'Symfony\Bridge\Doctrine\Form\\' => 'this part of the forms needs an entity manager: give the entities to a ChoiceType, or write a data transformer',
    ];
    private const string LISTENER = 'the listeners have no equivalent: run this code where the entity is written';

    /** The number of changes whose original code is in a comment. */
    public int $converted = 0;
    /** @var list<array{string, int, string}> the path, the line and what to do */
    public array $left = [];

    /** @param bool $isEntity whether the entities of the file are not converted yet */
    public function add(string $path, string $code, bool $isEntity = false): void
    {
        $this->converted += (int) preg_match_all('/(\/\*|\{#-?) '.Source::ORIGINAL.'\b/', $code);
        foreach (explode("\n", $code) as $i => $line) {
            if (1 === preg_match('/(?:\/\/|\{#-?) TODO eyrie: (.+?)(?: -?#\})?$/', $line, $m)) {
                $this->left[] = [$path, $i + 1, $m[1]];
            }
        }
        if (str_ends_with($path, '.php') && !$isEntity) {
            $this->names($path, $code);
        }
    }

    /** The classes of Doctrine that the code still imports. */
    private function names(string $path, string $code): void
    {
        $stmts = new ParserFactory()->createForNewestSupportedVersion()->parse($code) ?? [];
        $attributes = [];
        foreach (new NodeFinder()->findInstanceOf(new NodeTraverser(new NameResolver())->traverse($stmts), Attribute::class) as $attribute) {
            if (str_starts_with($attribute->name->toString(), 'Doctrine\ORM\Mapping\\')) {
                $arguments = implode(', ', array_filter(array_map(static fn (Arg $arg) => $arg->name?->toString(), $attribute->args)));
                $attributes[$attribute->name->getLast().('' === $arguments ? '' : "($arguments)")] ??= $attribute->getStartLine();
            }
        }
        foreach ($attributes as $name => $line) {
            $this->left[] = [$path, $line, "#[$name]: ".self::ADVICES['Doctrine\ORM\Mapping\\']];
        }
        foreach (new NodeFinder()->findInstanceOf($stmts, Stmt\Use_::class) as $import) {
            foreach ($import->uses as $use) {
                $name = $use->name->toString();
                if (!str_starts_with($name, 'Doctrine\\') && !str_starts_with($name, 'Symfony\Bridge\Doctrine\\') || str_starts_with($name.'\\', 'Doctrine\ORM\Mapping\\')) {
                    continue;
                }
                $advice = array_find(self::ADVICES, static fn (string $_, string $start) => str_starts_with($name, $start));
                $this->left[] = [$path, $use->getStartLine(), $name.(null === $advice ? '' : ': '.$advice)];
            }
        }
    }

    /** The configuration of Symfony that names Doctrine. */
    public function configuration(string $root): void
    {
        foreach (array_merge(...array_map(static fn (string $files) => glob($root.'/config/'.$files) ?: [], ['*.yaml', '*.php', 'packages/*.yaml', 'packages/*.php'])) as $path) {
            $lines = 'reference.php' === basename($path) ? [] : file($path, \FILE_IGNORE_NEW_LINES); // written by Symfony
            foreach ($lines ?: [] as $i => $line) {
                if (1 === preg_match('/^\s*[^#\s]*.*\bentity:\s*(\{|$)/', $line) && str_contains(basename($path), 'security')) {
                    $this->left[] = [$path, $i + 1, 'the provider "entity" is named "eyrie", with the same class and property'];
                } elseif (1 === preg_match('/^\s*[\'"]?auto_mapping\b/', $line) && str_contains(basename($path), 'validator')) {
                    $this->left[] = [$path, $i + 1, 'a relation that is not loaded is null for the validator, which refuses it: add #[Assert\DisableAutoMapping] to the relations of the entities'];
                } elseif (1 === preg_match('/^[^#]*\bdoctrine\b/i', $line)) {
                    $this->left[] = [$path, $i + 1, 'the configuration of Doctrine, to remove with its packages'];
                    break;
                }
            }
        }
    }
}
