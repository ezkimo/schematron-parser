<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use Brick\Math\BigDecimal;
use DOMNode;
use DOMNodeList;
use RuntimeException;

final class XPathDecimal
{
    public static function of(mixed $value): ?BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if ($value instanceof DOMNodeList || is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = $item;
            }
            if ($items === []) {
                return null;
            }
            if (count($items) !== 1) {
                throw new RuntimeException('Decimal value requires a single item');
            }
            $value = $items[0];
        }
        if ($value === null) {
            return null;
        }
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if ($value instanceof DOMNode) {
            $value = $value->textContent;
        }
        if (is_bool($value)) {
            $value = (int) $value;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new RuntimeException('Invalid decimal value');
        }
        return BigDecimal::of(trim((string) $value));
    }

    public static function arithmetic(?BigDecimal $left, ?BigDecimal $right, string $operator): ?BigDecimal
    {
        if ($left === null || $right === null) {
            return null;
        }
        return match ($operator) {
            '+' => $left->plus($right),
            '-' => $left->minus($right),
            '*' => $left->multipliedBy($right),
            default => throw new RuntimeException('Unsupported decimal operator: ' . $operator),
        };
    }

}
