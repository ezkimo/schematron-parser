<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;

final class XsDecimalFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'xs:decimal';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        return '\MMNewmedia\Schematron\Compiler\XPathDecimal::of(' . $arguments[0] . ')';
    }
}