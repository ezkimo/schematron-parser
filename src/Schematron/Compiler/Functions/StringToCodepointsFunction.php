<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class StringToCodepointsFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'string-to-codepoints';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'string-to-codepoints() expects exactly one argument, received: %s',
                count($arguments),
            ));
        }

        return 'array_map(static fn(string $character): int => mb_ord($character, "UTF-8"), '
            . 'preg_split("//u", (string) (' . $arguments[0] . '), -1, PREG_SPLIT_NO_EMPTY) ?: [])';
    }
}