<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class StringJoinFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'string-join';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) < 1 || count($arguments) > 2) {
            throw new RuntimeException(sprintf(
                'string-join() expects one or two arguments, received: %s',
                count($arguments),
            ));
        }

        $sequence = $arguments[0];
        $separator = $arguments[1] ?? "''";

        return '\implode((string) (' . $separator . '), array_map('
            . 'static fn($item): string => \\MMNewmedia\\Schematron\\Compiler\\XPathValue::stringValue($item), '
            . '\\MMNewmedia\\Schematron\\Compiler\\XPathValue::toSequence(' . $sequence . ')))';
    }
}