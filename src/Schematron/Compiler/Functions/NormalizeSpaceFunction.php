<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class NormalizeSpaceFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return $name === 'normalize-space';
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        if (count($arguments) > 1) {
            throw new RuntimeException(sprintf(
                'normalize-space expects zero or one argument, received: %s',
                count($arguments),
            ));
        }

        $argument = $arguments[0] ?? $context;
        return sprintf(
            "trim(preg_replace('/[ \\t\\r\\n]+/', ' ', \MMNewmedia\Schematron\Compiler\XPathValue::stringValue(%s))"
                . " ?? throw new \RuntimeException('normalize-space replacement failed'), ' ')",
            $argument,
        );
    }
}