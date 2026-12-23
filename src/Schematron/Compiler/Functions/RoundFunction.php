<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class RoundFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'round';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        $argumentCount = count($arguments);
        if ($argumentCount !== 1 && $argumentCount !== 2) {
            throw new RuntimeException(sprintf(
                'round() expects one or two arguments; received: %s', 
                $argumentCount
            ));
        }

        $precision = $argumentCount === 1 ? '0' : '(int) \MMNewmedia\Schematron\Compiler\XPathValue::number(' . $arguments[1] . ')';
        return '\MMNewmedia\Schematron\Compiler\XPathValue::roundNumber(' . $arguments[0] . ', ' . $precision . ')';
    }
}