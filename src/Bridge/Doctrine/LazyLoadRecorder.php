<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\Persisters\Entity\BasicEntityPersister;
use Twig\Template;

/**
 * Records the relations that Doctrine loads when the code reads them, for `eyrie-port`: a middleware of DBAL to enable while
 * the tests of the application run, before it is converted. Neither the SQL nor the values are recorded.
 *
 * @phpstan-type Frame array{function: string, line?: int, file?: string, class?: class-string, type?: '->'|'::', args?: list<mixed>, object?: object}
 * @phpstan-type Origin array{class: class-string, path: list<string>, loaded: array{string, int}|null}
 */
final class LazyLoadRecorder implements Middleware
{
    /** @var \WeakMap<object, Origin> where each entity comes from */
    private \WeakMap $origins;
    /** @var \WeakMap<object, array{object, string}> the entity and the relation that hold each entity not loaded yet */
    private \WeakMap $holders;
    /** @var \WeakMap<EntityManagerInterface, true> */
    private \WeakMap $managers;
    /** @var array<string, true> the lines already written */
    private array $written = [];

    /**
     * Creates the middleware, to register in the configuration of DBAL.
     *
     * @param string $file where the lazy loads are added, one on each line
     */
    public function __construct(private readonly string $file)
    {
        $this->origins = new \WeakMap();
        $this->holders = new \WeakMap();
        $this->managers = new \WeakMap();
    }

    /**
     * Listens to the statements of a connection: called by DBAL.
     *
     * @param Driver $driver the driver of the connection
     */
    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->queried(...)) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly \Closure $queried)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->queried) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly \Closure $queried)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare($sql), $this->queried) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly \Closure $queried)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                ($this->queried)();

                                return parent::execute();
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        ($this->queried)();

                        return parent::query($sql);
                    }
                };
            }
        };
    }

    private function queried(): void
    {
        $trace = debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT);
        foreach ($trace as $frame) {
            $object = $frame['object'] ?? null;
            $manager = match (true) {
                $object instanceof EntityManagerInterface => $object,
                $object instanceof AbstractQuery => $object->getEntityManager(),
                $object instanceof BasicEntityPersister => new \ReflectionProperty(BasicEntityPersister::class, 'em')->getValue($object),
                default => null,
            };
            if ($manager instanceof EntityManagerInterface && !isset($this->managers[$manager])) {
                $this->managers[$manager] = true;
                $manager->getEventManager()->addEventListener('postLoad', $this);
            }
        }
        $lazy = $this->lazy($trace);
        if (null === $lazy) {
            return;
        }
        [$owner, $relation] = $lazy;
        $origin = $this->origins[$owner] ?? ['class' => $owner::class, 'path' => [], 'loaded' => null];
        $line = json_encode([
            'class' => $origin['class'],
            'path' => [...$origin['path'], $relation],
            'loaded' => $origin['loaded'],
            'read' => self::place($trace),
            'in' => array_values(array_unique(array_map(static fn (array $frame) => $frame['class'].'::'.$frame['function'], array_filter($trace, static fn (array $frame) => isset($frame['class']) && !self::isVendor((string) new \ReflectionClass($frame['class'])->getFileName()))))),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        if (!isset($this->written[$line])) {
            $this->written[$line] = true;
            file_put_contents($this->file, $line, \FILE_APPEND | \LOCK_EX);
        }
    }

    /** @internal called by Doctrine */
    public function postLoad(PostLoadEventArgs $event): void
    {
        [$entity, $manager] = [$event->getObject(), $event->getObjectManager()];
        $trace = debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT);
        $lazy = $this->lazy($trace);
        $from = null === $lazy ? null : $this->origins[$lazy[0]] ?? null;
        $metadata = $manager->getClassMetadata($entity::class);
        if (null === $lazy || null === $from) {
            $place = self::place($trace);
            $this->origins[$entity] = ['class' => $metadata->getName(), 'path' => [], 'loaded' => $place];
        } else {
            $this->origins[$entity] = ['path' => [...$from['path'], $lazy[1]]] + $from;
        }
        foreach ($metadata->getAssociationNames() as $relation) {
            $value = $metadata->isSingleValuedAssociation($relation) ? $metadata->getFieldValue($entity, $relation) : null;
            if (\is_object($value) && $manager->getUnitOfWork()->isUninitializedObject($value)) {
                $this->holders[$value] ??= [$entity, $relation];
            }
        }
    }

    /**
     * The entity and the relation being loaded, or null for a query of the application.
     *
     * @param list<Frame> $trace
     *
     * @return array{object, string}|null
     */
    private function lazy(array $trace): ?array
    {
        // the user of the session is loaded by its identifier, though an entity may already refer to it
        if (array_any($trace, static fn (array $frame) => 'Symfony\Bridge\Doctrine\Security\User\EntityUserProvider' === ($frame['class'] ?? null))) {
            return null;
        }
        foreach ($trace as $frame) {
            $object = $frame['object'] ?? null;
            if ($object instanceof PersistentCollection) {
                $owner = $object->getOwner();

                return null === $owner ? null : [$owner, $object->getMapping()->fieldName];
            }
            $entity = $object instanceof BasicEntityPersister && 'loadById' === $frame['function'] ? $frame['args'][1] ?? null : null;
            if (\is_object($entity) && isset($this->holders[$entity])) {
                return $this->holders[$entity];
            }
        }

        return null;
    }

    /**
     * The first line outside of the packages: a file, or the name of a template.
     *
     * @param list<Frame> $trace
     *
     * @return array{string, int}|null
     */
    private static function place(array $trace): ?array
    {
        foreach ($trace as $i => $frame) {
            $line = $frame['line'] ?? 0;
            $template = $trace[$i + 1]['object'] ?? null;
            if ($template instanceof Template && str_starts_with($trace[$i + 1]['class'] ?? '', '__TwigTemplate_')) {
                // the lines of the compiled code, the last one first
                $compiled = array_find_key($template->getDebugInfo(), static fn (mixed $_, int|string $start) => $start <= $line);

                return [$template->getTemplateName(), null === $compiled ? 0 : (int) $template->getDebugInfo()[$compiled]];
            }
            if (isset($frame['file']) && !self::isVendor($frame['file'])) {
                return [$frame['file'], $line];
            }
        }

        return null;
    }

    private static function isVendor(string $file): bool
    {
        return '' === $file || __FILE__ === $file || str_contains($file, \DIRECTORY_SEPARATOR.'vendor'.\DIRECTORY_SEPARATOR) || str_contains($file, "eval()'d code");
    }
}
