<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class SumFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'sum';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) !== 1){
            throw new RuntimeException(sprintf(
                '%s expects exactly one argument',
                self::class,
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::aggregate(' . $arguments[0] . ", 'sum')";
    }
}
