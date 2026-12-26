<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Twig\Node\EmptyNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFunction;

/**
 * Reads a tag that only the application knows: its content is read as if the tag was not there.
 *
 * @internal
 */
final class TagParser extends AbstractTokenParser
{
    public function __construct(private readonly string $tag)
    {
    }

    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        if ('component' === $this->tag) {
            $arguments = [$this->parser->parseExpression()];
            if ($stream->nextIf(Token::NAME_TYPE, 'with')) {
                $arguments[] = $this->parser->parseExpression();
            }
            $stream->nextIf(Token::NAME_TYPE, 'only');
            $stream->expect(Token::BLOCK_END_TYPE);

            return $this->component($arguments, $token->getLine());
        }
        while (!$stream->test(Token::BLOCK_END_TYPE)) {
            $stream->next();
        }
        $stream->expect(Token::BLOCK_END_TYPE);

        return new EmptyNode($token->getLine());
    }

    /** @param list<AbstractExpression> $arguments */
    private function component(array $arguments, int $line): Node
    {
        return new PrintNode(new FunctionExpression(new TwigFunction('component'), new Nodes($arguments), $line), $line);
    }

    public function getTag(): string
    {
        return $this->tag;
    }
}
