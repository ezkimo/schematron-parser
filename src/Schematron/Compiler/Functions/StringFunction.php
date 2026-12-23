<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class StringFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'string';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) === 0) {
            return "\$xpath->evaluate('string(.)', {$context})";
        }

        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'string() expects zero or one argument, received: %s',
                count($arguments),
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::stringValue(' . $arguments[0] . ')';
    }
}