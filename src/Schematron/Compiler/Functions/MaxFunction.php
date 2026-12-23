<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class MaxFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'max';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        $argumentCount = count($arguments);
        if ($argumentCount !== 1) {
            throw new RuntimeException(sprintf(
                'max() expects exactly one argument, received: %s',
                $argumentCount
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::aggregate(' . $arguments[0] . ", 'max')";
    }
}
