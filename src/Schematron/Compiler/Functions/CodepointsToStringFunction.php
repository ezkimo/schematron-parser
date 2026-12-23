<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class CodepointsToStringFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'codepoints-to-string';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'codepoints-to-string() expects exactly one argument, received: %s',
                count($arguments),
            ));
        }

        return '\implode("", array_map('
            . 'static fn(mixed $codepoint): string => mb_chr((int) \MMNewmedia\Schematron\Compiler\XPathValue::number($codepoint), "UTF-8"), '
            . '\\MMNewmedia\\Schematron\\Compiler\\XPathValue::toSequence(' . $arguments[0] . ')))';
    }
}