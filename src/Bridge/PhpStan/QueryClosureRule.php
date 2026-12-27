<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\PhpStan;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Sql\Postgres;
use Eyrie\Sql\SqlLanguage;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports the query closures that cannot be translated to SQL, or to MongoDB for the documents, with the engine that translates them at run time.
 *
 * @implements Rule<Expr\MethodCall>
 */
final class QueryClosureRule implements Rule
{
    /** the last analysed file, and its closures by position */
    private string $file = '';
    /** @var array<int, array{int, string|null}> */
    private array $closures = [];

    public function getNodeType(): string
    {
        return Expr\MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Node\Identifier || !isset(Warmer::OPERATORS[$node->name->toString()])) {
            return [];
        }
        $closures = array_filter(array_map(static fn ($arg) => $arg instanceof Node\Arg ? $arg->value : null, $node->args), static fn ($value) => $value instanceof Expr\ArrowFunction || $value instanceof Expr\Closure);
        // a where() of another library is not a query: only the types tell them apart
        if ([] === $closures || [] === array_intersect(Warmer::QUERIES, $scope->getType($node->var)->getObjectClassNames())) {
            return [];
        }
        $file = $scope->getTraitReflection()?->getFileName() ?? $scope->getFile();
        if ($file !== $this->file) {
            $this->closures = iterator_to_array(new Warmer(new LambdaCompiler(new SqlLanguage(new Postgres()), null), new LambdaCompiler(new MongoLanguage(), null))->translate($file));
            $this->file = $file;
        }
        $errors = [];
        foreach ($closures as $closure) {
            [$line, $error] = $this->closures[$closure->getStartFilePos()] ?? [0, null];
            if (null === $error) {
                continue;
            }
            // the message names the file and the line: PHPStan shows them, and a baseline must not depend on them
            if (1 === preg_match('/ \('.preg_quote($file, '/').':(\d+)\)/', $error, $match)) {
                $line = (int) $match[1];
                $error = str_replace($match[0], '', $error);
            }
            $errors[] = RuleErrorBuilder::message('Query closure: '.preg_replace('/ on lines \d+-\d+ of '.preg_quote($file, '/').'/', '', $error))
                ->identifier('eyrie.untranslatable')
                ->line($line)
                ->build();
        }

        return $errors;
    }
}
