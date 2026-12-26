<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PhpParser\Token;

/**
 * A PHP file of the project, whose tree is changed: what did not change is written back as it was.
 *
 * @internal
 */
final class Source
{
    /** The attribute that gives the file of a node. */
    public const string FILE = 'eyrie_file';
    public const string ORIGINAL = '@doctrine';
    public const string TODO = '// TODO eyrie: ';

    /** @var array<Stmt> */
    public array $stmts;
    public bool $isChanged = false;

    /**
     * @param array<Stmt>  $original
     * @param array<Token> $tokens
     */
    private function __construct(public readonly string $path, private readonly string $code, private readonly array $original, private readonly array $tokens)
    {
        /** @var array<Stmt> $stmts */
        $stmts = new NodeTraverser(new CloningVisitor())->traverse($original);
        $this->stmts = $stmts;
    }

    public static function read(string $path, ?string $code = null): self
    {
        $code ??= (string) file_get_contents($path);
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $stmts = $parser->parse($code) ?? [];
        $file = new class($path) extends NodeVisitorAbstract {
            public function __construct(private readonly string $path)
            {
            }

            public function enterNode(Node $node): null
            {
                $node->setAttribute(Source::FILE, $this->path);

                return null;
            }
        };
        /** @var array<Stmt> $stmts */
        $stmts = new NodeTraverser(new NameResolver(options: ['replaceNodes' => false]), $file)->traverse($stmts);

        return new self($path, $code, $stmts, $parser->getTokens());
    }

    /** The full name of a class that the code gives. */
    public static function name(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return ($resolved instanceof Name ? $resolved : $name)->toString();
    }

    /** The original code of some nodes in a row, without the indentation of the first line. */
    public function text(Node $first, ?Node $last = null): string
    {
        $start = $first->getStartFilePos();
        $code = substr($this->code, $start, ($last ?? $first)->getEndFilePos() + 1 - $start);
        $line = strrpos(substr($this->code, 0, $start), "\n");
        $indent = substr($this->code, false === $line ? 0 : $line + 1, $start - (false === $line ? 0 : $line + 1));

        return '' === trim($indent) && '' !== $indent ? str_replace("\n".$indent, "\n", $code) : $code;
    }

    public static function hasOriginal(Node $node): bool
    {
        return array_any($node->getComments(), static fn (Comment $comment) => str_contains($comment->getText(), self::ORIGINAL));
    }

    /** Keeps the original code above a statement, with what the developer has to check. */
    public static function keep(Stmt $stmt, ?string $original, string ...$todos): void
    {
        $comments = $stmt->getComments();
        $texts = array_map(static fn (Comment $comment) => $comment->getText(), $comments);
        $added = [];
        if (null !== $original && !self::hasOriginal($stmt)) {
            $added[] = new Comment('/* '.self::ORIGINAL."\n".str_replace('*/', '*\/', $original)."\n*/");
        }
        foreach ($todos as $todo) {
            $text = self::TODO.str_replace(["\r", "\n"], ' ', $todo);
            if (!\in_array($text, $texts, true)) {
                $texts[] = $text;
                $added[] = new Comment($text);
            }
        }
        $stmt->setAttribute('comments', [...$added, ...$comments]);
    }

    public function print(): string
    {
        $this->shorten();
        /** @var array<Stmt> $original */
        $original = $this->original;

        $code = new Printer(['shortArraySyntax' => true, 'phpVersion' => PhpVersion::getNewestSupported()])->printFormatPreserving($this->stmts, $original, $this->tokens);

        // the printer puts no empty line around the members that it adds
        return (string) preg_replace(['/(^[ \t]*(?:\*\/|\/\/ TODO eyrie: .*)\n)[ \t]+\n/m', '/^([ \t]*)\*\/\n\1\/\* '.self::ORIGINAL.'\n/m', '/^ +use FindsEntities;\n(?=\S| +\S)/m', '/^ +private const string ENTITY = .*;\n(?= +\S)/m'], ['$1', '', "$0\n", "$0\n"], $code);
    }

    /** Imports the classes of the generated code, and removes the imports that nothing uses any more. */
    private function shorten(): void
    {
        foreach ($this->stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $stmt->stmts = $this->imported($stmt->stmts, $stmt->name?->toString() ?? '');
            }
        }
        if (!array_any($this->stmts, static fn (Stmt $stmt) => $stmt instanceof Stmt\Namespace_)) {
            $this->stmts = $this->imported($this->stmts, '');
        }
    }

    /**
     * @param array<Stmt> $stmts
     *
     * @return array<Stmt>
     */
    private function imported(array $stmts, string $namespace): array
    {
        $stmts = $this->pruned($stmts);
        $finder = new NodeFinder();
        $aliases = $taken = [];
        foreach ($stmts as $stmt) {
            foreach ($stmt instanceof Stmt\Use_ && Stmt\Use_::TYPE_NORMAL === $stmt->type ? $stmt->uses : [] as $use) {
                $aliases[strtolower($use->name->toString())] = $use->getAlias()->toString();
                $taken[strtolower($use->getAlias()->toString())] = strtolower($use->name->toString());
            }
            $prefix = $stmt instanceof Stmt\GroupUse ? $stmt->prefix->toString().'\\' : '';
            foreach ($stmt instanceof Stmt\GroupUse ? $stmt->uses : [] as $use) {
                $aliases[strtolower($prefix.$use->name->toString())] = $use->getAlias()->toString();
                $taken[strtolower($use->getAlias()->toString())] = strtolower($prefix.$use->name->toString());
            }
            if ($stmt instanceof Stmt\ClassLike && null !== $stmt->name) {
                $taken[strtolower($stmt->name->toString())] = strtolower(ltrim($namespace.'\\'.$stmt->name->toString(), '\\'));
            }
        }
        // a short name that the code reads in its own namespace
        foreach ($finder->findInstanceOf($stmts, Name::class) as $name) {
            $resolved = $name->getAttribute('resolvedName');
            if (-1 !== $name->getStartFilePos() && $name->isUnqualified() && $resolved instanceof Name) {
                $taken[$name->toLowerString()] ??= $resolved->toLowerString();
            }
        }
        $new = [];
        $names = new class($namespace, $aliases, $taken, $new) extends NodeVisitorAbstract {
            /**
             * @param array<string, string> $aliases
             * @param array<string, string> $taken
             * @param array<string, string> $new
             */
            public function __construct(private readonly string $namespace, private array $aliases, private array $taken, public array &$new)
            {
            }

            public function leaveNode(Node $node): ?Name
            {
                if (!$node instanceof Name\FullyQualified || -1 !== $node->getStartFilePos()) {
                    return null;
                }
                $full = $node->toString();
                $key = strtolower($full);
                $short = $node->getLast();
                if (isset($this->aliases[$key])) {
                    return new Name($this->aliases[$key]);
                }
                if (!\in_array($this->taken[strtolower($short)] ?? $key, [$key], true) || ('' !== $this->namespace && !str_contains($full, '\\'))) {
                    return null;
                }
                $this->taken[strtolower($short)] = $key;
                if (0 !== strcasecmp(substr($full, 0, -\strlen($short) - 1), $this->namespace)) {
                    $this->aliases[$key] = $short;
                    $this->new[$key] = $full;
                }

                return new Name($short);
            }
        };
        /** @var array<Stmt> $stmts */
        $stmts = new NodeTraverser($names)->traverse($stmts);
        if ([] === $new) {
            return $stmts;
        }

        return self::inserted($stmts, array_values($new));
    }

    /**
     * @param array<Stmt>  $stmts
     * @param list<string> $names
     *
     * @return array<Stmt>
     */
    private static function inserted(array $stmts, array $names): array
    {
        $isImport = static fn (Stmt $stmt) => $stmt instanceof Stmt\Use_ && Stmt\Use_::TYPE_NORMAL === $stmt->type;
        if (!array_any($stmts, $isImport)) {
            $first = 0;
            foreach (array_values($stmts) as $i => $stmt) {
                $first = $stmt instanceof Stmt\Declare_ ? $i + 1 : $first;
            }
            sort($names);
            array_splice($stmts, $first, 0, array_map(static fn (string $name) => new Stmt\Use_([new Node\UseItem(new Name($name))]), $names));

            return $stmts;
        }
        foreach ($names as $name) {
            $position = 0;
            foreach ($stmts = array_values($stmts) as $i => $stmt) {
                if ($stmt instanceof Stmt\Use_ && $isImport($stmt) && (0 === $position || 0 > strcasecmp($stmt->uses[0]->name->toString(), $name))) {
                    $position = 0 > strcasecmp($stmt->uses[0]->name->toString(), $name) ? $i + 1 : $i;
                }
            }
            array_splice($stmts, $position, 0, [new Stmt\Use_([new Node\UseItem(new Name($name))])]);
        }

        return $stmts;
    }

    /**
     * Removes the imports of Doctrine that were used, and are not any more.
     *
     * @param array<Stmt> $stmts
     *
     * @return array<Stmt>
     */
    private function pruned(array $stmts): array
    {
        $finder = new NodeFinder();
        $used = [];
        $read = static function (Node $node) use (&$used): void {
            if ($node instanceof Name && !$node instanceof Name\FullyQualified) {
                $used[strtolower($node->getFirst())] = true;
            }
        };
        $documented = '';
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Use_ || $stmt instanceof Stmt\GroupUse) {
                continue;
            }
            foreach ($finder->find([$stmt], static fn () => true) as $node) {
                $read($node);
                $documented .= null === $node->getDocComment() || str_contains($node->getDocComment()->getText(), self::ORIGINAL) ? '' : $node->getDocComment()->getText();
            }
        }
        foreach ($stmts as $i => $stmt) {
            if (!$stmt instanceof Stmt\Use_ || Stmt\Use_::TYPE_NORMAL !== $stmt->type) {
                continue;
            }
            $kept = array_values(array_filter($stmt->uses, static fn (Node\UseItem $use) => !(str_starts_with($use->name->toString(), 'Doctrine\\') || str_starts_with($use->name->toString(), 'Symfony\\Bridge\\Doctrine\\'))
                || isset($used[strtolower($use->getAlias()->toString())]) || !str_starts_with($use->name->toString(), 'Symfony\\') && 1 === preg_match('/\b'.preg_quote($use->getAlias()->toString(), '/').'\b/', $documented)));
            if ([] === $kept) {
                unset($stmts[$i]);
            } elseif (\count($kept) !== \count($stmt->uses)) {
                $stmt->uses = $kept;
            }
        }

        return array_values($stmts);
    }
}
