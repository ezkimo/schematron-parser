<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class XsIntegerFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'xs:integer';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'xs:integer() expects exactly one argument, received: %s',
                count($arguments),
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::integer(' . $arguments[0] . ')';
    }
}