<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class TranslateFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'translate';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 3) {
            throw new RuntimeException(sprintf(
                'translate() expects exactly three arguments, received: %s',
                count($arguments),
            ));
        }

        [$value, $sourceCharacters, $targetCharacters] = $arguments;

        return '(function(string $value, string $source, string $target): string {'
            . '$sourceCharacters = preg_split("//u", $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];'
            . '$targetCharacters = preg_split("//u", $target, -1, PREG_SPLIT_NO_EMPTY) ?: [];'
            . '$translations = [];'
            . 'foreach ($sourceCharacters as $index => $character) {'
            . 'if (!array_key_exists($character, $translations)) {'
            . '$translations[$character] = $targetCharacters[$index] ?? "";'
            . '}}'
            . 'return strtr($value, $translations);'
            . '})((string) (' . $value . '), (string) (' . $sourceCharacters . '), (string) (' . $targetCharacters . '))';
    }
}