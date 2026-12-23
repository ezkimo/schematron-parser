<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class AvgFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'avg';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        $argumentCount = count($arguments);
        if ($argumentCount !== 1) {
            throw new RuntimeException(sprintf(
                'avg() expects exactly one argument, received: %s',
                $argumentCount
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::aggregate(' . $arguments[0] . ", 'avg')";
    }
}
