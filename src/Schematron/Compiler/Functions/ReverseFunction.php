<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class ReverseFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'reverse';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'reverse() expects exactly one argument, received: %s',
                count($arguments),
            ));
        }

        return '\\array_reverse(\\MMNewmedia\\Schematron\\Compiler\\XPathValue::toSequence('
            . $arguments[0] . '))';
    }
}