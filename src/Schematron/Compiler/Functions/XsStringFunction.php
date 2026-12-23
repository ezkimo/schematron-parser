<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class XsStringFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'xs:string';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'xs:string() expects exactly one argument, received: %s',
                count($arguments),
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::stringValue(' . $arguments[0] . ')';
    }
}