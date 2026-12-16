<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\PhpCsFixer;

use Eyrie\Closure\Warmer;
use PhpCsFixer\Fixer\WhitespacesAwareFixerInterface;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\Analyzer\ArgumentsAnalyzer;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;
use PhpCsFixer\WhitespacesFixerConfig;

/**
 * Writes a query with one call per line when the closures of several calls share a line: PHP only tells the line of a
 * closure, so two closures that look the same there cannot always be told apart.
 *
 * A query is recognized by the names of its methods, without its type: another library with the same ones is formatted too.
 */
final class OneQueryClosurePerLineFixer implements WhitespacesAwareFixerInterface
{
    private WhitespacesFixerConfig $whitespaces;

    public function __construct()
    {
        $this->whitespaces = new WhitespacesFixerConfig();
    }

    public function setWhitespacesConfig(WhitespacesFixerConfig $config): void
    {
        $this->whitespaces = $config;
    }

    public function getName(): string
    {
        return 'Eyrie/one_query_closure_per_line';
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        return new FixerDefinition(
            'The closures of two calls of a query must not be on the same line.',
            [new CodeSample("<?php\n\$names = \$db->from(User::class)->where(fn (User \$u) => \$u->active)->select(fn (User \$u) => \$u->name)->toList();\n")],
        );
    }

    /** Before the fixers of the indentation, and of the arguments on several lines (30). */
    public function getPriority(): int
    {
        return 35;
    }

    public function isRisky(): bool
    {
        return false;
    }

    public function supports(\SplFileInfo $file): bool
    {
        return true;
    }

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isAnyTokenKindsFound([\T_FN, \T_FUNCTION]) && $tokens->isAnyTokenKindsFound(Token::getObjectOperatorKinds());
    }

    public function fix(\SplFileInfo $file, Tokens $tokens): void
    {
        $chains = $this->chains($tokens);
        $calls = array_count_values(array_filter(array_merge(...array_map(static fn (array $chain) => array_column($chain, 'line'), $chains))));
        $breaks = [];
        foreach ($chains as $chain) {
            if (!array_any($chain, static fn (array $call) => null !== $call['line'] && 1 < $calls[$call['line']])) {
                continue;
            }
            $indent = self::indent($tokens, $chain[0]['operator']).(self::startsLine($tokens, $chain[0]['operator']) ? '' : $this->whitespaces->getIndent());
            // the calls after from(), or from the first one with a closure
            $from = array_keys(array_column($chain, 'name'), 'from', true);
            $first = [] === $from ? (int) array_find_key($chain, static fn (array $call) => null !== $call['line']) : end($from) + 1;
            foreach (\array_slice($chain, $first) as ['operator' => $operator, 'end' => $end]) {
                if (self::startsLine($tokens, $operator)) {
                    continue;
                }
                // what was already on several lines moves with its call
                for ($i = $operator; $i < $end; ++$i) {
                    if ($tokens[$i]->isWhitespace() && str_contains($tokens[$i]->getContent(), "\n")) {
                        $tokens[$i] = new Token([\T_WHITESPACE, $tokens[$i]->getContent().$this->whitespaces->getIndent()]);
                    }
                }
                $breaks[$tokens[$operator - 1]->isWhitespace() ? $operator - 1 : $operator] = $this->whitespaces->getLineEnding().$indent;
            }
        }
        krsort($breaks); // from the end: a new token moves the next ones
        foreach ($breaks as $index => $whitespace) {
            $tokens->ensureWhitespaceAtIndex($index, 0, $whitespace);
        }
    }

    /**
     * The chains of method calls, in the order of the file, without the ones inside the closure of a query.
     *
     * @return list<non-empty-list<array{operator: int, name: string, end: int, line: int|null}>> the line is the one of the closure
     */
    private function chains(Tokens $tokens): array
    {
        $analyzer = new ArgumentsAnalyzer();
        $chains = $ends = $seen = [];
        $line = 1;
        $lines = [];
        foreach ($tokens as $index => $token) {
            $lines[$index] = $line;
            $line += substr_count($token->getContent(), "\n");
        }
        for ($index = 0, $count = \count($tokens); $index < $count; ++$index) {
            $index = $ends[$index] ?? $index;
            $chain = [];
            for ($operator = $index; null !== $operator && !isset($seen[$operator]) && $tokens[$operator]->isObjectOperator(); $operator = $tokens->getNextMeaningfulToken($end)) {
                $name = (int) $tokens->getNextMeaningfulToken($operator);
                $open = (int) $tokens->getNextMeaningfulToken($name);
                if (!$tokens[$name]->isGivenKind(\T_STRING) || !$tokens[$open]->equals('(')) {
                    break;
                }
                $seen[$operator] = true;
                $end = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_PARENTHESIS, $open);
                $closure = isset(Warmer::OPERATORS[$tokens[$name]->getContent()])
                    ? array_find(array_keys($analyzer->getArguments($tokens, $open, $end)), static fn (int $start) => self::isClosure($tokens, $start))
                    : null;
                if (null !== $closure) {
                    $ends[$open] = $end;
                }
                $chain[] = ['operator' => $operator, 'name' => $tokens[$name]->getContent(), 'end' => $end, 'line' => null === $closure ? null : $lines[$tokens->getNextMeaningfulToken($closure - 1) ?? $closure]];
            }
            if ([] !== $chain) {
                $chains[] = $chain;
            }
        }

        return $chains;
    }

    /** Whether an argument is a closure, `static` or not. */
    private static function isClosure(Tokens $tokens, int $start): bool
    {
        $index = (int) $tokens->getNextMeaningfulToken($start - 1);
        if ($tokens[$index]->isGivenKind(\T_STATIC)) {
            $index = (int) $tokens->getNextMeaningfulToken($index);
        }

        return $tokens[$index]->isGivenKind([\T_FN, \T_FUNCTION]);
    }

    /** Whether a token is the first one of its line. */
    private static function startsLine(Tokens $tokens, int $index): bool
    {
        return $tokens[$index - 1]->isWhitespace() && str_contains($tokens[$index - 1]->getContent(), "\n");
    }

    /** The indentation of the line of a token. */
    private static function indent(Tokens $tokens, int $index): string
    {
        while (0 < --$index) {
            $content = $tokens[$index]->getContent();
            if (str_contains($content, "\n")) {
                return $tokens[$index]->isWhitespace() ? substr($content, (int) strrpos($content, "\n") + 1) : '';
            }
        }

        return '';
    }
}
