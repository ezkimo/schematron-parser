<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Ast;

readonly class SequenceNode extends AbstractNode
{
    /** @param list<AbstractNode> $items */
    public function __construct(public array $items) {}
}
