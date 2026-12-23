<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler\Functions;

use Override;
use RuntimeException;

final class CastableAsFunction implements XPathFunctionInterface
{
    #[Override]
    public function supports(string $name): bool
    {
        return str_starts_with($name, 'castable-as:');
    }

    #[Override]
    public function compile(array $arguments, string $context): string
    {
        return $this->compileForType('', $arguments, $context);
    }

    public function compileForType(string $name, array $arguments, string $context): string
    {
        if (count($arguments) !== 1) {
            throw new RuntimeException(sprintf(
                'castable-as expects one argument, received: %s',
                count($arguments),
            ));
        }

        $type = substr($name, strlen('castable-as:'));
        return match ($type) {
            'xs:string' => 'true',
            'xs:integer' => "preg_match('/^[+-]?\\\\d+$/D', trim((string) ({$arguments[0]}))) === 1",
            'xs:decimal' => "preg_match('/^[+-]?(?:\\\\d+(?:\\\\.\\\\d*)?|\\\\.\\\\d+)$/D', trim((string) ({$arguments[0]}))) === 1",
            default => throw new RuntimeException(sprintf('Unsupported castable-as type: %s', $type)),
        };
    }
}