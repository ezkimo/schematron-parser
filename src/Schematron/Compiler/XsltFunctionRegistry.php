<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use RuntimeException;

final class XsltFunctionRegistry
{
    /** @var array<string, callable(mixed...): mixed> */
    private array $functions = [];

    public function register(string $name, callable $function): void
    {
        $this->functions[$name] = $function;
    }

    /** @param list<mixed> $arguments */
    public function call(string $name, array $arguments): mixed
    {
        if (!isset($this->functions[$name])) {
            throw new RuntimeException(sprintf('Unknown XSLT function: %s', $name));
        }

        return ($this->functions[$name])(...$arguments);
    }
}