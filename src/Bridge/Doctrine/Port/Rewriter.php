<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Eyrie\Query;
use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Applies the plans of the functions to their files, and keeps the original statements in comments.
 *
 * @internal
 */
final class Rewriter
{
    /** @var array<string, array<string, Expr|list<Stmt>>> by file, then by position */
    private array $replaced = [];
    /** @var array<string, list<array{Stmt, Stmt}>> by file, the first and the last statement of a changed part */
    private array $ranges = [];
    /** @var array<string, array<string, list<Stmt>>> by file, then by position of the statement that they come before */
    private array $before = [];
    /** @var array<string, array<string, list<Stmt>>> */
    private array $after = [];
    /** @var array<string, array<string, list<string>>> by file, then by position of the statement */
    private array $todos = [];

    public function add(Plan $plan): void
    {
        foreach ($plan->replaced as $node) {
            $this->replaced[self::file($node)][self::key($node)] = $plan->replaced[$node];
        }
        foreach ($plan->before as $stmt) {
            $this->before[self::file($stmt)][self::key($stmt)] = [...$this->before[self::file($stmt)][self::key($stmt)] ?? [], ...$plan->before[$stmt]];
        }
        foreach ($plan->after as $stmt) {
            $this->after[self::file($stmt)][self::key($stmt)] = $plan->after[$stmt];
        }
        foreach ($plan->changes as [$stmts, $notes]) {
            if ([] === $stmts) {
                continue;
            }
            $this->ranges[self::file($stmts[0])][] = self::range($stmts);
            foreach ($notes as $note) {
                $this->todos[self::file($stmts[0])][self::key($stmts[0])][] = $note;
            }
        }
        foreach ($plan->failures as [$stmt, $reason]) {
            $this->todos[self::file($stmt)][self::key($stmt)][] = $reason;
        }
    }

    public function apply(Source $source): void
    {
        $replaced = $this->replaced[$source->path] ?? [];
        $todos = $this->todos[$source->path] ?? [];
        if ([] === $replaced && [] === $todos && !isset($this->before[$source->path])) {
            return;
        }
        $source->isChanged = true;
        $starts = $ends = [];
        foreach ($this->merged($source->path) as [$first, $last]) {
            $starts[self::key($first)] = $source->text($first, $last);
            $ends[self::key($last)] = self::key($first);
        }
        $source->stmts = $this->rewritten($source->stmts, $replaced, $todos, $starts, $ends, $this->before[$source->path] ?? [], $this->after[$source->path] ?? []);
    }

    /** Changes the type of the query that a method returns. */
    public function returned(Stmt\ClassMethod|Stmt\Function_ $function, string $entity): void
    {
        $query = new Name\FullyQualified(Query::class);
        $function->returnType = $function->returnType instanceof Node\NullableType ? new Node\NullableType($query) : $query;
        $doc = $function->getDocComment();
        $type = '\Eyrie\Query<'.substr((string) strrchr('\\'.$entity, '\\'), 1).'>';
        if (null === $doc) {
            $function->setDocComment(new Doc("/** @return $type */"));
        } else {
            $function->setDocComment(new Doc((string) preg_replace('/(@return\s+)\\\\?(?:\w+\\\\)*(?:QueryBuilder|Query)\b(<[^>]*>)?/', '$1'.addcslashes($type, '\\$'), $doc->getText())));
        }
    }

    private static function file(Node $node): string
    {
        $file = $node->getAttribute(Source::FILE);

        return \is_string($file) ? $file : '';
    }

    private static function key(Node $node): string
    {
        return ($node instanceof Stmt ? 'S' : 'E').$node->getStartFilePos().':'.$node->getEndFilePos();
    }

    /** @return list<Node> the statements around a node, the closest one last, with the node */
    private static function path(Stmt $stmt): array
    {
        $path = [$stmt];
        for ($parent = $stmt->getAttribute('parent'); $parent instanceof Node && !$parent instanceof Stmt\ClassLike; $parent = $parent->getAttribute('parent')) {
            array_unshift($path, $parent);
        }

        return $path;
    }

    /**
     * The statements of the same block that hold all the others.
     *
     * @param non-empty-list<Stmt> $stmts
     *
     * @return array{Stmt, Stmt}
     */
    private static function range(array $stmts): array
    {
        $paths = array_map(self::path(...), $stmts);
        $depth = 0;
        while (array_all($paths, static fn (array $path) => isset($path[$depth + 1]) && $path[$depth] === $paths[0][$depth])) {
            ++$depth;
        }
        $shared = $paths[0][$depth - 1] ?? null;
        $level = array_map(static fn (array $path) => $path[$depth], $paths);
        if (array_any($level, static fn (Node $node) => !$node instanceof Stmt || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_ || $node instanceof Stmt\Case_ || $node instanceof Stmt\Catch_)) {
            for ($i = $depth - 1; 0 < $i && !$shared instanceof Stmt; --$i) {
                $shared = $paths[0][$i - 1];
            }

            return $shared instanceof Stmt ? [$shared, $shared] : [$stmts[0], $stmts[0]];
        }
        usort($level, static fn (Node $a, Node $b) => $a->getStartFilePos() <=> $b->getStartFilePos());
        [$first, $last] = [$level[0], $level[\count($level) - 1]];
        \assert($first instanceof Stmt && $last instanceof Stmt);

        return [$first, $last];
    }

    /** @return list<array{Stmt, Stmt}> without the ranges that are inside of another one */
    private function merged(string $file): array
    {
        $ranges = $this->ranges[$file] ?? [];
        usort($ranges, static fn (array $a, array $b) => [$a[0]->getStartFilePos(), $b[1]->getEndFilePos()] <=> [$b[0]->getStartFilePos(), $a[1]->getEndFilePos()]);
        $merged = [];
        foreach ($ranges as [$first, $last]) {
            $previous = array_pop($merged);
            if (null === $previous) {
                $merged[] = [$first, $last];
            } elseif ($first->getStartFilePos() > $previous[1]->getEndFilePos()) {
                array_push($merged, $previous, [$first, $last]);
            } elseif ($last->getEndFilePos() <= $previous[1]->getEndFilePos()) {
                $merged[] = $previous;
            } else {
                $merged[] = [$previous[0], $last];
            }
        }

        return $merged;
    }

    /**
     * @param array<Stmt>                    $stmts
     * @param array<string, Expr|list<Stmt>> $replaced
     * @param array<string, list<string>>    $todos
     * @param array<string, string>          $starts   the original code by first statement
     * @param array<string, string>          $ends     the first statement by last statement
     * @param array<string, list<Stmt>>      $before
     * @param array<string, list<Stmt>>      $after
     *
     * @return array<Stmt>
     */
    private function rewritten(array $stmts, array $replaced, array $todos, array $starts, array $ends, array $before, array $after): array
    {
        $visitor = new class($replaced, $todos, $starts, $ends, $before, $after, self::key(...)) extends NodeVisitorAbstract {
            /** @var list<Comment> the comments of the removed statements */
            private array $comments = [];
            /** @var list<string> */
            private array $todosLeft = [];
            private ?string $original = null;

            /**
             * @param array<string, Expr|list<Stmt>> $replaced
             * @param array<string, list<string>>    $todos
             * @param array<string, string>          $starts
             * @param array<string, string>          $ends
             * @param array<string, list<Stmt>>      $before
             * @param array<string, list<Stmt>>      $after
             * @param \Closure(Node): string         $key
             */
            public function __construct(private readonly array $replaced, private readonly array $todos, private readonly array $starts, private readonly array $ends, private readonly array $before, private readonly array $after, private readonly \Closure $key)
            {
            }

            public function enterNode(Node $node): ?Node
            {
                $new = null;
                // what replaces a call can be its receiver, which is replaced too
                for ($next = $node; $next instanceof Expr && -1 !== $next->getStartFilePos(); $next = $new) {
                    $replaced = $this->replaced[($this->key)($next)] ?? null;
                    if (!$replaced instanceof Expr || $replaced === $new) {
                        break;
                    }
                    $new = $replaced;
                }

                return $new;
            }

            /** @return Stmt|list<Stmt>|int|null */
            public function leaveNode(Node $node): Stmt|array|int|null
            {
                foreach ($node->getSubNodeNames() as $name) {
                    $child = $node->{$name};
                    if ('stmts' === $name && \is_array($child)) {
                        $node->{$name} = $this->block($child);
                    }
                }

                return null;
            }

            /**
             * @param array<mixed> $stmts
             *
             * @return list<Stmt>
             */
            public function block(array $stmts): array
            {
                $block = [];
                foreach ($stmts as $stmt) {
                    if (!$stmt instanceof Stmt) {
                        continue;
                    }
                    $key = -1 === $stmt->getStartFilePos() ? '' : ($this->key)($stmt);
                    array_push($block, ...$this->before[$key] ?? []);
                    $this->original ??= $this->starts[$key] ?? null;
                    array_push($this->todosLeft, ...$this->todos[$key] ?? []);
                    $new = $this->replaced[$key] ?? [$stmt];
                    $new = \is_array($new) ? $new : [$stmt];
                    if ([] === $new) {
                        array_push($this->comments, ...$stmt->getComments());
                    } else {
                        if ($new !== [$stmt]) {
                            // the blocks inside have their own comments
                            [$original, $todos, $comments] = [$this->original, $this->todosLeft, $this->comments];
                            $this->original = null;
                            $this->todosLeft = $this->comments = [];
                            /** @var list<Stmt> $new */
                            $new = new NodeTraverser($this)->traverse($new);
                            [$this->original, $this->todosLeft, $this->comments] = [$original, $todos, $comments];
                            $new[0]->setAttribute('comments', $stmt->getComments());
                        }
                        $this->flush($new[0]);
                    }
                    array_push($block, ...$new, ...$this->after[$key] ?? []);
                    if (isset($this->ends[$key]) && null !== $this->original) {
                        $block[] = $nothing = new Stmt\Nop();
                        $this->flush($nothing);
                    }
                }

                return $block;
            }

            private function flush(Stmt $stmt): void
            {
                $stmt->setAttribute('comments', [...$this->comments, ...$stmt->getComments()]);
                if (null !== $this->original || [] !== $this->todosLeft) {
                    Source::keep($stmt, $this->original, ...array_unique($this->todosLeft));
                }
                $this->original = null;
                $this->comments = $this->todosLeft = [];
            }
        };
        /** @var array<Stmt> $stmts */
        $stmts = new NodeTraverser($visitor)->traverse($stmts);

        return array_any($stmts, static fn (Stmt $stmt) => $stmt instanceof Stmt\Namespace_) ? $stmts : $visitor->block($stmts);
    }
}
