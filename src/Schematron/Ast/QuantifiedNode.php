<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Ast;

readonly class QuantifiedNode extends AbstractNode
{
    public function __construct(
        public string $quantifier, // every|some
        public string $variable,
        public AbstractNode $in,
        public AbstractNode $satisfies,
    ) {}
}
