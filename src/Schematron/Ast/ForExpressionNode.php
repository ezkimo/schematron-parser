<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Ast;

readonly class ForExpressionNode extends AbstractNode
{
    public function __construct(
        public string $variable,
        public AbstractNode $in,
        public AbstractNode $return,
    ) {}
}
