<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use Closure;
use RuntimeException;

final class XPathGlobalVariables
{
    /** @var array<string, Closure(): mixed> */
    private array $definitions = [];

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, true> */
    private array $evaluating = [];

    /** @param Closure(): mixed $definition */
    public function register(string $name, Closure $definition): void
    {
        $this->definitions[$name] = $definition;
    }

    public function get(string $name): mixed
    {
        if (array_key_exists($name, $this->values)) {
            return $this->values[$name];
        }
        if (isset($this->evaluating[$name])) {
            throw new RuntimeException('Circular global Schematron variable: ' . $name);
        }
        if (!isset($this->definitions[$name])) {
            throw new RuntimeException('Unknown global Schematron variable: ' . $name);
        }
        $this->evaluating[$name] = true;
        try {
            return $this->values[$name] = ($this->definitions[$name])();
        } finally {
            unset($this->evaluating[$name]);
        }
    }
}
