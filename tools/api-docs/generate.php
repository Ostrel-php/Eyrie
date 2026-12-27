<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * Writes the API reference, docs/api/*.md, from the docblocks of the public classes (ADR 0014).
 * `make docs-api` runs it; the CI fails when the committed pages differ from the code.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

$mapping = array_map(static fn (string $name) => "Eyrie\\Mapping\\$name", ['Entity', 'Column', 'PrimaryKey', 'Generated', 'NotMapped', 'Version', 'SoftDelete', 'Tenant', 'ForeignKey', 'ReferencedBy', 'LinkedBy', 'Index', 'Unique', 'Check', 'ValueObject', 'Trigger', 'SqlFunction']);
$exceptions = array_map(static fn (string $name) => "Eyrie\\Exception\\$name", ['EyrieException', 'LogicException', 'InvalidArgumentException', 'RuntimeException', 'UntranslatableExpression', 'MappingException', 'StaleEntityException', 'LockNotAvailableException', 'TransactionCancelledException', 'WriteConflictException', 'InvalidCursorException', 'MigrationException']);

/** @var array<string, array{title: string, description: string, intro: string, classes: list<class-string>}> $pages */
$pages = [
    'database' => ['title' => 'Database', 'description' => 'The entry point: queries, writes, transactions, filters, tenants and raw SQL.', 'intro' => 'A `Database` wraps a PDO connection. It starts the queries, writes the entities and runs the transactions. `filtered()`, `forTenant()` and `allTenants()` return copies that share its connection.', 'classes' => [Eyrie\Database::class]],
    'query' => ['title' => 'Query', 'description' => 'The operators of a query on an entity, and the methods that run it.', 'intro' => 'A `Query` is created by `$db->from(Entity::class)`. Each operator returns a new query, so that a query can be kept and reused. Nothing is sent to the database before a method that runs it: `toList()`, `first()`, `count()`, `any()`, the aggregates, `page()`, `foreach`, `delete()`, `update()` and `softDelete()`. The closures are translated at that moment, or by `warm()` and the code tools.', 'classes' => [Eyrie\Query::class]],
    'groups' => ['title' => 'Groups', 'description' => 'The groups of a query, returned by groupBy().', 'intro' => 'A `Groups` is returned by `Query::groupBy()`. Its operators apply to the groups, as `HAVING` and `ORDER BY` of their results.', 'classes' => [Eyrie\Groups::class]],
    'page' => ['title' => 'Page', 'description' => 'A page of results: by cursor with Query::page(), or by number with Results.', 'intro' => 'A `Page` holds the entities of a page, and the cursors of the next and previous pages.', 'classes' => [Eyrie\Page::class, Eyrie\Results::class]],
    'finds-entities' => ['title' => 'FindsEntities', 'description' => 'The finders of a repository: find(), findBy(), findOneBy() and the others.', 'intro' => 'A trait for the repositories that come from Doctrine: their callers do not change.', 'classes' => [Eyrie\FindsEntities::class]],
    'tracker' => ['title' => 'Tracker', 'description' => 'The change tracking of chosen entities, returned by Database::track().', 'intro' => 'A `Tracker` is returned by `$db->track(...$entities)`. It keeps a snapshot of each entity, and `save()` writes the columns that changed since.', 'classes' => [Eyrie\Tracker::class]],
    'extension' => ['title' => 'Filters and logging', 'description' => 'The interfaces that an application implements: Filter and QueryLogger.', 'intro' => 'Eyrie calls these interfaces, which the application implements.', 'classes' => [Eyrie\Filter::class, Eyrie\QueryLogger::class]],
    'migrations' => ['title' => 'Migrations', 'description' => 'Generating, running and checking the SQL migrations from PHP.', 'intro' => 'The commands `eyrie:migrations:*` and `eyrie:schema:check`, and `vendor/bin/eyrie`, call this class. An application can call it too, such as in a deployment script.', 'classes' => [Eyrie\Schema\Migrations::class]],
    'mapping' => ['title' => 'Mapping attributes', 'description' => 'Every attribute of the mapping, with its options.', 'intro' => 'The attributes are in the namespace `Eyrie\Mapping`. A mapping that breaks a rule throws a `MappingException` the first time that its entity is used, and the PHPStan rule reports it before.', 'classes' => $mapping],
    'documents' => ['title' => 'Documents', 'description' => 'The document mapper for MongoDB, experimental: the store, its queries, and the mapping attributes.', 'intro' => 'Everything on this page is experimental: it may change in a minor version. The guide [Documents of MongoDB](../guides/documents.md) shows how to use these classes together. The attributes of `Eyrie\Mapping` that the documents share with the entities are in the [mapping reference](mapping.md).', 'classes' => [Eyrie\Document\DocumentStore::class, Eyrie\Document\DocumentQuery::class, Eyrie\Document\DocumentElements::class, Eyrie\Document\DocumentGroups::class, Eyrie\Document\DocumentTracker::class, Eyrie\Document\Indexes::class, Eyrie\Document\Mapping\Document::class, Eyrie\Document\Mapping\ListOf::class, Eyrie\Document\Mapping\StoredAs::class]],
    'exceptions' => ['title' => 'Exceptions', 'description' => 'The exceptions that Eyrie throws, and when.', 'intro' => 'Every exception that Eyrie throws implements `Eyrie\Exception\EyrieException`: `catch (EyrieException $e)` catches all of them. The errors of PDO and of the database, such as a duplicate key, are `\PDOException`.', 'classes' => $exceptions],
    'bridges' => ['title' => 'Bridges', 'description' => 'The classes of the integrations: Symfony, Laravel, connection URLs, Ostrel and the console commands.', 'intro' => 'The bundle of Symfony and the provider of Laravel are configured, not called: see their guides. These classes can be used directly: the commands of migrations, for instance, in an application of the Symfony console.', 'classes' => [Eyrie\Bridge\ConnectionFactory::class, Eyrie\Bridge\Doctrine\LazyLoadRecorder::class, Eyrie\Bridge\Ostrel\QueryPaginator::class, Eyrie\Bridge\Ostrel\QueryFilter::class, Eyrie\Bridge\Console\GenerateMigrationCommand::class, Eyrie\Bridge\Console\RunMigrationsCommand::class, Eyrie\Bridge\Console\MigrationStatusCommand::class, Eyrie\Bridge\Console\CheckSchemaCommand::class, Eyrie\Bridge\Console\CheckIndexesCommand::class, Eyrie\Bridge\Console\CreateIndexesCommand::class, Eyrie\Bridge\Symfony\Attribute\MapEntity::class, Eyrie\Bridge\Symfony\Validator\UniqueEntity::class, Eyrie\Bridge\Symfony\Security\EntityUserProvider::class, Eyrie\Bridge\Laravel\Auth\EntityUserProvider::class, Eyrie\Bridge\Laravel\Rules\Unique::class, Eyrie\Bridge\Laravel\Rules\Exists::class]],
];

/**
 * @return array{text: string, params: array<string, array{type: string, text: string}>, return: ?array{type: string, text: string}, throws: list<array{type: string, text: string}>, internal: bool}
 */
function docblock(string|false $comment): array
{
    $doc = ['text' => '', 'params' => [], 'return' => null, 'throws' => [], 'internal' => false];
    if (false === $comment) {
        return $doc;
    }
    $lines = array_map(static fn (string $line) => preg_replace('/^\s*\*\s?/', '', $line) ?? '', explode("\n", trim(substr($comment, 3, -2))));
    $text = [];
    $tag = null;
    foreach ($lines as $line) {
        if (1 === preg_match('/^@(\S+)\s*(.*)$/', $line, $m)) {
            $tag = null;
            if ('internal' === $m[1]) {
                $doc['internal'] = true;
            } elseif ('param' === $m[1] && 1 === preg_match('/^(.*?)\s*(?:\.\.\.)?\$(\w+)\s*(.*)$/', $m[2], $p)) {
                $doc['params'][$p[2]] = ['type' => $p[1], 'text' => $p[3]];
                $tag = ['params', $p[2]];
            } elseif ('return' === $m[1] || 'throws' === $m[1]) {
                [$type, $rest] = type($m[2]);
                'return' === $m[1] ? $doc['return'] = ['type' => $type, 'text' => $rest] : $doc['throws'][] = ['type' => $type, 'text' => $rest];
                $tag = 'return' === $m[1] ? ['return'] : ['throws', array_key_last($doc['throws'])];
            }
            continue;
        }
        if (null !== $tag) {
            $entry = &$doc[$tag[0]];
            if (isset($tag[1])) {
                $entry = &$entry[$tag[1]];
            }
            $entry['text'] = trim($entry['text'].' '.trim($line));
            unset($entry);
            continue;
        }
        $text[] = $line;
    }
    $doc['text'] = trim(implode("\n", $text));

    return $doc;
}

/** @return array{string, string} the type at the start of a tag, and the rest */
function type(string $value): array
{
    $depth = 0;
    for ($i = 0, $n = strlen($value); $i < $n; ++$i) {
        $char = $value[$i];
        $depth += match ($char) {
            '<', '(', '{', '[' => 1,
            '>', ')', '}', ']' => -1,
            default => 0,
        };
        if (0 === $depth && ' ' === $char && !str_ends_with(rtrim(substr($value, 0, $i)), ':')) {
            return [substr($value, 0, $i), trim(substr($value, $i))];
        }
    }

    return [$value, ''];
}

function typeName(?ReflectionType $type): string
{
    return match (true) {
        null === $type => '',
        $type instanceof ReflectionNamedType => ($type->allowsNull() && 'mixed' !== $type->getName() && 'null' !== $type->getName() ? '?' : '').($type->isBuiltin() || in_array($type->getName(), ['self', 'static'], true) ? '' : '\\').$type->getName(),
        $type instanceof ReflectionUnionType => implode('|', array_map(typeName(...), $type->getTypes())),
        default => (string) $type,
    };
}

function signature(ReflectionMethod $method): string
{
    $params = array_map(static function (ReflectionParameter $p): string {
        $text = (null === $p->getType() ? '' : typeName($p->getType()).' ').($p->isVariadic() ? '...' : '').'$'.$p->getName();

        return $p->isDefaultValueAvailable() ? $text.' = '.value($p) : $text;
    }, $method->getParameters());
    $return = $method->hasReturnType() ? ': '.typeName($method->getReturnType()) : '';
    return 'public '.($method->isStatic() ? 'static ' : '').'function '.$method->getName().'('.implode(', ', $params).')'.$return;
}

function value(ReflectionParameter $p): string
{
    if ($p->isDefaultValueConstant()) {
        return '\\'.ltrim((string) $p->getDefaultValueConstantName(), '\\');
    }
    $value = $p->getDefaultValue();

    return match (true) {
        null === $value => 'null',
        [] === $value => '[]',
        $value instanceof UnitEnum => '\\'.$value::class.'::'.$value->name,
        is_array($value) => str_replace(["\n", '  '], ['', ''], var_export($value, true)),
        default => var_export($value, true),
    };
}

function cell(string $text): string
{
    return '' === $text ? '' : str_replace(['|', "\n"], ['\|', ' '], $text);
}

/** @param ReflectionClass<object> $class */
function parameters(ReflectionMethod $method, array $doc, ReflectionClass $class): string
{
    if ([] === $method->getParameters()) {
        return '';
    }
    $rows = ['| Parameter | Type | Default | Description |', '|---|---|---|---|'];
    foreach ($method->getParameters() as $p) {
        $tag = $doc['params'][$p->getName()] ?? null;
        $text = $tag['text'] ?? '';
        if ('' === $text && $p->isPromoted()) {
            $text = docblock($class->getProperty($p->getName())->getDocComment())['text'];
        }
        $type = '' !== ($tag['type'] ?? '') ? $tag['type'] : typeName($p->getType());
        if ('' === $text) {
            $GLOBALS['missing'][] = $class->getShortName().'::'.$method->getName().'($'.$p->getName().')';
        }
        $rows[] = sprintf('| `%s$%s` | `%s` | %s | %s |', $p->isVariadic() ? '...' : '', $p->getName(), cell($type), $p->isDefaultValueAvailable() ? '`'.cell(value($p)).'`' : '', cell($text));
    }

    return implode("\n", $rows)."\n\n";
}

/** @param ReflectionClass<object> $class */
function method(ReflectionMethod $method, ReflectionClass $class): string
{
    $doc = docblock($method->getDocComment());
    $name = '__construct' === $method->getName() ? ([] !== $class->getAttributes(Attribute::class) ? 'Options' : 'Constructor') : $method->getName().'()';
    $out = "### $name\n\n```php\n".signature($method)."\n```\n\n";
    $out .= '' === $doc['text'] ? '' : $doc['text']."\n\n";
    if ('' === $doc['text'] && !('__construct' === $method->getName() && [] !== $class->getAttributes(Attribute::class))) {
        $GLOBALS['missing'][] = $class->getShortName().'::'.$method->getName().'()';
    }
    $out .= parameters($method, $doc, $class);
    if (null !== $doc['return'] && 'void' !== $doc['return']['type']) {
        $out .= '**Returns** `'.$doc['return']['type'].'`'.('' === $doc['return']['text'] ? '' : ': '.$doc['return']['text'])."\n\n";
    }
    foreach ($doc['throws'] as $throws) {
        $out .= '**Throws** `'.$throws['type'].'`'.('' === $throws['text'] ? '' : ': '.$throws['text'])."\n\n";
    }

    return $out;
}

/**
 * The short name of a class, after its framework when both have one.
 *
 * @param ReflectionClass<object> $class
 */
function title(ReflectionClass $class): string
{
    $shared = 1 < count(array_filter(array_merge(...array_column($GLOBALS['pages'], 'classes')), static fn (string $name) => str_ends_with($name, '\\'.$class->getShortName())));

    return ($shared && 1 === preg_match('/^Eyrie\\\\Bridge\\\\(\w+)/', $class->getName(), $match) ? $match[1].': ' : '').$class->getShortName();
}

/** @param class-string $name */
function page(string $name): string
{
    $class = new ReflectionClass($name);
    $doc = docblock($class->getDocComment());
    $kind = match (true) {
        $class->isInterface() => 'interface',
        $class->isTrait() => 'trait',
        [] !== $class->getAttributes(Attribute::class) => 'attribute',
        $class->isFinal() => 'final class',
        default => 'class',
    };
    $out = '## '.title($class)."\n\n```php\n".$kind.' '.$name;
    if (false !== $parent = $class->getParentClass()) {
        $out .= ' extends \\'.$parent->getName();
    }
    $interfaces = array_values(array_filter($class->getInterfaceNames(), static fn (string $i) => !in_array($i, ['Stringable', 'Throwable', 'Traversable', 'IteratorAggregate'], true) && !(false !== $parent && $parent->implementsInterface($i))));
    $out .= [] === $interfaces ? '' : ' implements \\'.implode(', \\', $interfaces);
    $out .= "\n```\n\n".('' === $doc['text'] ? '' : $doc['text']."\n\n");
    if ('attribute' === $kind) {
        $target = $class->getAttributes(Attribute::class)[0]->newInstance()->flags;
        $out .= '**Applies to:** '.implode(', ', array_keys(array_filter([
            'a class' => $target & Attribute::TARGET_CLASS,
            'a property' => $target & Attribute::TARGET_PROPERTY,
            'a parameter' => Attribute::TARGET_PARAMETER === $target,
            'a method' => $target & Attribute::TARGET_METHOD,
        ]))).(($target & Attribute::IS_REPEATABLE) ? ', repeatable' : '')."\n\n";
    }
    foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $propertyDoc = docblock($property->getDocComment());
        if ($propertyDoc['internal'] || $property->getDeclaringClass()->getName() !== $name || 'attribute' === $kind || 'exceptions' === $GLOBALS['current'] && $property->isPromoted() && '' === $propertyDoc['text']) {
            continue;
        }
        $out .= '### $'.$property->getName()."\n\n```php\npublic ".($property->isReadOnly() ? 'readonly ' : '').typeName($property->getType()).' $'.$property->getName()."\n```\n\n".('' === $propertyDoc['text'] ? '' : $propertyDoc['text']."\n\n");
    }
    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $methodDoc = docblock($method->getDocComment());
        if ($methodDoc['internal'] || $method->getDeclaringClass()->getName() !== $name || ('exceptions' === $GLOBALS['current'] && '__construct' === $method->getName())) {
            continue;
        }
        $out .= method($method, $class);
    }

    return $out;
}

$directory = dirname(__DIR__, 2).'/docs/api';
is_dir($directory) || mkdir($directory);
$index = "---\ntitle: API reference\ndescription: Every public class of Eyrie, with its methods, parameters, return values and exceptions.\n---\n\n<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->\n\nThe public API of Eyrie is what these pages describe: the compatibility promise of [ADR 0014][adr] covers it. The other classes are marked `@internal`, and may change in any version. The guides explain how to use these classes together.\n\n| Page | Classes |\n|---|---|\n";
foreach ($pages as $file => $page) {
    $GLOBALS['current'] = $file;
    $body = "---\ntitle: ".json_encode($page['title'])."\ndescription: ".json_encode($page['description'])."\n---\n\n<!-- Generated from the docblocks by `make docs-api`: edit the code, not this page. -->\n\n{$page['intro']}\n\n";
    $body .= implode("\n\n", array_map(static fn (string $class) => rtrim(page($class)), $page['classes']));
    file_put_contents("$directory/$file.md", rtrim($body)."\n");
    $index .= "| [{$page['title']}]($file.md) | ".implode(', ', array_map(static fn (string $c) => '`'.title(new ReflectionClass($c)).'`', $page['classes']))." |\n";
}
file_put_contents("$directory/index.md", $index."\n[adr]: https://github.com/Ostrel-php/Eyrie/blob/main/docs/adr/0014-public-api-and-compatibility.md\n");
echo count($pages)." pages written in docs/api\n";
foreach ($GLOBALS['missing'] ?? [] as $missing) {
    fwrite(\STDERR, "No description: $missing\n");
}
