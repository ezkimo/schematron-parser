<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

final class XPathVariableName
{
    public static function toPhp(string $name): string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $name) === 1
            && !in_array($name, ['context', 'xpath', 'node', 'nodes', 'result', 'value', 'values', 'item', 'this', 'GLOBALS'], true)
        ) {
            return '$' . $name;
        }

        return '$__xpath_' . bin2hex($name);
    }
}