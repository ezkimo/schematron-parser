<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class DistinctValuesFunction implements NodeSetAwareFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'distinct-values';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        $argumentCount = count($arguments);
        if ($argumentCount !== 1) {
            throw new RuntimeException(sprintf(
                'distinct-values() expects exactly one argument, received: %s',
                $argumentCount
            ));
        }

        return '\MMNewmedia\Schematron\Compiler\XPathValue::distinctValues(' . $arguments[0] . ')';
    }
}
