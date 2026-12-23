<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMNode;
use DOMNodeList;

final class XPathValue
{
    /** @var list<array<string, mixed>> Stack of bound quantified/for variable frames */
    private static array $variableFrames = [];

    /**
     * @param list<mixed> $items
     * @return list<mixed>
     */
    public static function sequence(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if ($item instanceof DOMNodeList || is_array($item)) {
                foreach ($item as $value) {
                    $result[] = $value;
                }
            } elseif ($item !== null) {
                $result[] = $item;
            }
        }
        return $result;
    }

    /** @return list<mixed> */
    public static function distinctValues(mixed $value): array
    {
        $result = [];
        foreach (self::sequence([$value]) as $item) {
            $item = $item instanceof DOMNode ? $item->textContent : $item;
            foreach ($result as $previous) {
                if ((is_float($item) && is_nan($item) && is_float($previous) && is_nan($previous))
                    || self::generalComparison($item, $previous, '=')
                ) {
                    continue 2;
                }
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * @param iterable<DOMNode> $nodes
     * @param list<iterable<DOMNode>> $exclusions
     * @return list<DOMNode>
     */
    public static function excludeNodes(iterable $nodes, array $exclusions): array
    {
        $excluded = [];
        foreach ($exclusions as $sequence) {
            foreach ($sequence as $node) {
                $excluded[] = $node;
            }
        }
        $result = [];
        foreach ($nodes as $node) {
            foreach ($excluded as $earlier) {
                if ($node->isSameNode($earlier)) {
                    continue 2;
                }
            }
            $result[] = $node;
        }
        return $result;
    }

    /** @param iterable<DOMNode> ...$sequences
     * @return list<DOMNode>
     */
    public static function unionNodes(iterable ...$sequences): array
    {
        $result = [];
        foreach ($sequences as $sequence) {
            foreach ($sequence as $node) {
                if (!$node instanceof DOMNode) {
                    throw new \RuntimeException('XPath union requires nodes');
                }
                foreach ($result as $previous) {
                    if ($node->isSameNode($previous)) {
                        continue 2;
                    }
                }
                $result[] = $node;
            }
        }
        usort($result, static function (DOMNode $left, DOMNode $right): int {
            $position = $left->compareDocumentPosition($right);
            if (($position & DOMNode::DOCUMENT_POSITION_DISCONNECTED) !== 0) {
                return 0;
            }
            return ($position & DOMNode::DOCUMENT_POSITION_FOLLOWING) !== 0 ? -1
                : (($position & DOMNode::DOCUMENT_POSITION_PRECEDING) !== 0 ? 1 : 0);
        });
        return $result;
    }

    /** @param list<mixed> $values
     * @return list<mixed>
     */
    public static function pathResult(array $values): array
    {
        $hasNodes = false;
        $hasAtomicValues = false;
        foreach ($values as $value) {
            if ($value instanceof DOMNode) {
                $hasNodes = true;
            } else {
                $hasAtomicValues = true;
            }
        }
        if ($hasNodes && $hasAtomicValues) {
            throw new \RuntimeException('XPath path cannot mix nodes and atomic values');
        }
        return $hasNodes ? self::unionNodes($values) : $values;
    }

    public static function generalComparison(mixed $left, mixed $right, string $operator): bool
    {
        foreach (self::sequence([$left]) as $leftItem) {
            foreach (self::sequence([$right]) as $rightItem) {
                $leftValue = $leftItem;
                $rightValue = $rightItem;
                $leftUntyped = $leftValue instanceof DOMNode;
                $rightUntyped = $rightValue instanceof DOMNode;
                if ($leftValue instanceof DOMNode && is_bool($rightValue)) {
                    $leftValue = self::castBoolean($leftValue->textContent);
                }
                if ($rightValue instanceof DOMNode && is_bool($leftValue)) {
                    $rightValue = self::castBoolean($rightValue->textContent);
                }
                if ($leftValue instanceof DOMNode) {
                    $leftValue = $leftValue->textContent;
                }
                if ($rightValue instanceof DOMNode) {
                    $rightValue = $rightValue->textContent;
                }
                if ($leftUntyped && (is_int($rightValue) || is_float($rightValue) || $rightValue instanceof BigDecimal)) {
                    $leftValue = self::number($leftValue);
                    if (is_nan($leftValue)) {
                        throw new \RuntimeException('Invalid numeric value in XPath comparison');
                    }
                }
                if ($rightUntyped && (is_int($leftValue) || is_float($leftValue) || $leftValue instanceof BigDecimal)) {
                    $rightValue = self::number($rightValue);
                    if (is_nan($rightValue)) {
                        throw new \RuntimeException('Invalid numeric value in XPath comparison');
                    }
                }
                if ((is_string($leftValue) && !is_string($rightValue))
                    || (is_string($rightValue) && !is_string($leftValue))
                ) {
                    throw new \RuntimeException('Incompatible types in XPath comparison');
                }
                if ((is_float($leftValue) && is_nan($leftValue))
                    || (is_float($rightValue) && is_nan($rightValue))
                ) {
                    if ($operator === '!=') {
                        return true;
                    }
                    continue;
                }
                if ($leftValue instanceof BigDecimal || $rightValue instanceof BigDecimal) {
                    if (is_float($leftValue) || is_float($rightValue)) {
                        $a = self::number($leftValue);
                        $b = self::number($rightValue);
                        if (is_nan($a) || is_nan($b)) {
                            if ($operator === '!=') {
                                return true;
                            }
                            continue;
                        }
                        $comparison = $a <=> $b;
                    } else {
                        $a = XPathDecimal::of($leftValue);
                        $b = XPathDecimal::of($rightValue);
                        if ($a === null || $b === null) {
                            continue;
                        }
                        $comparison = $a->compareTo($b);
                    }
                } elseif (is_string($leftValue) && is_string($rightValue)) {
                    $comparison = strcmp($leftValue, $rightValue);
                } else {
                    $comparison = $leftValue <=> $rightValue;
                }
                if (match ($operator) {
                    '=' => $comparison === 0,
                    '!=' => $comparison !== 0,
                    '<' => $comparison < 0,
                    '>' => $comparison > 0,
                    '<=' => $comparison <= 0,
                    '>=' => $comparison >= 0,
                    default => throw new \RuntimeException('Unsupported comparison: ' . $operator),
                }) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function externalValue(mixed $value): mixed
    {
        if ($value instanceof BigDecimal) {
            return $value->toFloat();
        }
        if (is_array($value)) {
            return array_map(self::externalValue(...), $value);
        }
        return $value;
    }

    public static function scalarValue(mixed $value): mixed
    {
        return $value instanceof DOMNode || $value instanceof DOMNodeList || is_array($value)
            ? self::stringValue($value)
            : $value;
    }

    public static function number(mixed $value): float
    {
        $value = self::scalarValue($value);
        if ($value instanceof BigDecimal) {
            return $value->toFloat();
        }
        if ($value === null) {
            return NAN;
        }
        if (is_string($value)) {
            $value = trim($value);
            return match ($value) {
                'INF' => INF,
                '-INF' => -INF,
                default => is_numeric($value) ? (float) $value : NAN,
            };
        }
        return (float) $value;
    }

    public static function arithmetic(mixed $left, mixed $right, string $operator): BigDecimal|float|null
    {
        if ($left === null || $right === null) {
            return null;
        }
        if (($left instanceof BigDecimal || is_int($left))
            && ($right instanceof BigDecimal || is_int($right))
        ) {
            $a = XPathDecimal::of($left);
            $b = XPathDecimal::of($right);
            if ($a === null || $b === null) {
                return null;
            }
            return match ($operator) {
                '+' => $a->plus($b),
                '-' => $a->minus($b),
                '*' => $a->multipliedBy($b),
                'div' => $a->dividedBy(
                    $b,
                    max(18, $a->strippedOfTrailingZeros()->getScale() - $b->strippedOfTrailingZeros()->getScale() + 18),
                    RoundingMode::HalfUp,
                ),
                default => throw new \RuntimeException('Unsupported arithmetic: ' . $operator),
            };
        }
        $a = self::number($left);
        $b = self::number($right);
        return match ($operator) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            'div' => $a / $b,
            default => throw new \RuntimeException('Unsupported arithmetic: ' . $operator),
        };
    }

    public static function aggregate(mixed $values, string $function): BigDecimal|float|null
    {
        $items = self::sequence([$values]);
        if ($items === []) {
            return $function === 'sum' ? 0.0 : null;
        }
        $decimal = true;
        foreach ($items as $item) {
            if (!$item instanceof BigDecimal && !is_int($item)) {
                $decimal = false;
                break;
            }
        }
        $result = null;
        foreach ($items as $item) {
            $item = $decimal ? XPathDecimal::of($item) : self::number($item);
            if (is_float($item) && is_nan($item)) {
                return NAN;
            }
            if ($result === null) {
                $result = $item;
            } elseif ($function === 'sum' || $function === 'avg') {
                $result = self::arithmetic($result, $item, '+');
            } elseif (self::generalComparison($item, $result, $function === 'min' ? '<' : '>')) {
                $result = $item;
            }
        }
        return $function === 'avg' ? self::arithmetic($result, count($items), 'div') : $result;
    }

    public static function roundNumber(mixed $value, int $precision = 0): BigDecimal|float|null
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof BigDecimal) {
            if ($precision < 0) {
                return $value->withPointMovedLeft(-$precision)
                    ->toScale(0, RoundingMode::HalfCeiling)
                    ->withPointMovedRight(-$precision);
            }
            return $value->toScale($precision, RoundingMode::HalfCeiling);
        }
        $number = self::number($value);
        return round($number, $precision, $number < 0 ? PHP_ROUND_HALF_DOWN : PHP_ROUND_HALF_UP);
    }

    public static function numericFunction(mixed $value, string $function): BigDecimal|float|null
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof BigDecimal) {
            return match ($function) {
                'abs' => $value->abs(),
                'floor' => $value->toScale(0, RoundingMode::Floor),
                'ceiling' => $value->toScale(0, RoundingMode::Ceiling),
                default => throw new \RuntimeException('Unsupported numeric function: ' . $function),
            };
        }
        $number = self::number($value);
        return match ($function) {
            'abs' => abs($number),
            'floor' => floor($number),
            'ceiling' => ceil($number),
            default => throw new \RuntimeException('Unsupported numeric function: ' . $function),
        };
    }

    /** @return list<int> */
    public static function integerRange(mixed $start, mixed $end): array
    {
        $start = (int) self::number($start);
        $end = (int) self::number($end);
        return $start <= $end ? range($start, $end) : [];
    }

    public static function integer(mixed $value): int|BigDecimal|null
    {
        if ($value instanceof DOMNodeList || is_array($value)) {
            $values = self::toSequence($value);
            if ($values === []) {
                return null;
            }
            if (count($values) !== 1) {
                throw new \RuntimeException('Integer value requires a single item');
            }
            $value = $values[0];
        }
        if ($value === null) {
            return null;
        }
        if ($value instanceof DOMNode) {
            $value = $value->textContent;
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        if ($value instanceof BigDecimal) {
            $value = (string) $value->toScale(0, RoundingMode::Down);
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value) && $value < PHP_INT_MAX && $value >= PHP_INT_MIN) {
            return (int) $value;
        }
        if (!is_string($value) || preg_match('/^\s*([+-]?)([0-9]+)\s*$/D', $value, $matches) !== 1) {
            throw new \RuntimeException('Invalid xs:integer value');
        }

        $digits = ltrim($matches[2], '0');
        if ($digits === '') {
            return 0;
        }
        $negative = $matches[1] === '-';
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
        $normalized = ($negative ? '-' : '') . $digits;
        if (strlen($digits) < strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0)) {
            return (int) $normalized;
        }
        return BigDecimal::of($normalized);
    }

    public static function modulo(mixed $left, mixed $right): BigDecimal|int|float|null
    {
        if ($left === null || $right === null) {
            return null;
        }
        if (($left instanceof BigDecimal || $right instanceof BigDecimal)
            && !is_float($left) && !is_float($right)
        ) {
            $a = XPathDecimal::of($left);
            $b = XPathDecimal::of($right);
            return $a === null || $b === null ? null : $a->remainder($b);
        }
        if (is_string($left) && preg_match('/^-?[0-9]+$/D', $left) === 1 && strlen($left) >= strlen((string) PHP_INT_MAX)) {
            if (!is_int($right)
                && !(is_float($right) && is_finite($right) && floor($right) === $right)
                && !(is_string($right) && preg_match('/^[+-]?[0-9]+$/D', $right) === 1)
            ) {
                throw new \RuntimeException('Large integer modulo requires an integer divisor');
            }
            $divisor = (int) $right;
            if ($divisor === 0) {
                throw new \DivisionByZeroError('Modulo by zero');
            }
            if ($divisor > intdiv(PHP_INT_MAX - 9, 10) || $divisor < -intdiv(PHP_INT_MAX - 9, 10)) {
                throw new \RuntimeException('Modulo divisor is too large');
            }
            $negative = str_starts_with($left, '-');
            $digits = $negative ? substr($left, 1) : $left;
            $divisor = abs($divisor);
            $remainder = 0;
            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % $divisor;
            }
            return $negative ? -$remainder : $remainder;
        }

        if (self::number($right) === 0.0) {
            throw new \DivisionByZeroError('Modulo by zero');
        }
        return fmod(self::number($left), self::number($right));
    }

    public static function castBoolean(mixed $value): bool
    {
        if ($value === true || $value === 1 || $value === 1.0) {
            return true;
        }
        if ($value === false || $value === 0 || $value === 0.0) {
            return false;
        }
        if (is_string($value)) {
            return match (trim($value)) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw new \RuntimeException('Invalid xs:boolean value: ' . $value),
            };
        }
        throw new \RuntimeException('Invalid xs:boolean value');
    }

    /**
     * Pushes a new variable scope for a quantified or for expression.
     */
    public static function pushVariable(string $name, mixed $value): void
    {
        self::$variableFrames[] = [$name => $value];
    }

    /**
     * Updates the variable bound by the innermost scope of the given name.
     */
    public static function setVariable(string $name, mixed $value): void
    {
        if (self::$variableFrames !== []) {
            self::$variableFrames[array_key_last(self::$variableFrames)][$name] = $value;
        }
    }

    public static function popVariable(): void
    {
        array_pop(self::$variableFrames);
    }

    /**
     * Returns the value of the nearest bound variable with the given name,
     * or null when no such variable is in scope.
     */
    public static function variable(string $name): mixed
    {
        for ($i = count(self::$variableFrames) - 1; $i >= 0; $i--) {
            if (array_key_exists($name, self::$variableFrames[$i])) {
                return self::$variableFrames[$i][$name];
            }
        }

        return null;
    }

    /**
     * Appends a for-expression result, flattening inner for-expression arrays
     * so multi-binding `for $a in ..., $b in ... return expr` yields a flat
     * sequence (XPath 2.0 semantics).
     *
     * @param array<int, mixed> $result
     * @return array<int, mixed>
     */
    public static function appendForResult(array $result, mixed $value): array
    {
        if ($value instanceof DOMNodeList || is_array($value)) {
            foreach ($value as $item) {
                $result[] = $item;
            }

            return $result;
        }

        if ($value !== null) {
            $result[] = $value;
        }
        return $result;
    }

    /**
     * Equivalent of XPath 1.0 string() for a node-set: string value of the
     * first node in document order, or '' for an empty node-set.
     *
     * @param DOMNode|DOMNodeList<DOMNode>|array<int, DOMNode|scalar>|scalar|null $nodes
     */
    public static function stringValue(mixed $nodes): string
    {
        if ($nodes instanceof BigDecimal) {
            return (string) $nodes->strippedOfTrailingZeros();
        }
        if (is_bool($nodes)) {
            return $nodes ? 'true' : 'false';
        }
        if ($nodes instanceof DOMNode) {
            return $nodes->textContent;
        }

        if ($nodes instanceof DOMNodeList) {
            foreach ($nodes as $node) {
                return $node->textContent;
            }

            return '';
        }

        if (is_array($nodes)) {
            foreach ($nodes as $node) {
                if ($node instanceof DOMNode) {
                    return $node->textContent;
                }

                return self::stringValue($node);
            }

            return '';
        }

        if ($nodes === null) {
            return '';
        }

        return (string) $nodes;
    }

    /**
     * Effective boolean value of an XPath value.
     *
     * Unlike PHP's boolean cast, a non-empty node-set and the string "0" are
     * both true. Empty sequences, empty strings, null and numeric zero are false;
     * sequences of multiple atomic values have no effective boolean value.
     */
    public static function booleanValue(mixed $nodes): bool
    {
        if ($nodes instanceof BigDecimal) {
            return !$nodes->isZero();
        }
        if ($nodes instanceof DOMNodeList) {
            return $nodes->length > 0;
        }

        if (is_array($nodes)) {
            if ($nodes === []) {
                return false;
            }
            $first = reset($nodes);
            if ($first instanceof DOMNode) {
                return true;
            }
            if (count($nodes) !== 1) {
                throw new \RuntimeException('Effective boolean value is undefined for multiple atomic values');
            }
            return self::booleanValue($first);
        }

        if ($nodes instanceof DOMNode) {
            return true;
        }

        if (is_string($nodes)) {
            return $nodes !== '';
        }

        if (is_int($nodes) || is_float($nodes)) {
            return $nodes != 0 && !is_nan((float) $nodes);
        }

        return $nodes !== null && $nodes !== false;
    }

    /**
     * Normalizes a value into an iterable sequence for XPath for/quantified expressions.
     *
     * @return array<int, mixed>
     */
    public static function toSequence(mixed $value): array
    {
        if ($value instanceof \DOMNodeList) {
            $items = [];
            foreach ($value as $node) {
                $items[] = $node;
            }
            return $items;
        }

        if (is_array($value)) {
            return array_values($value);
        }

        if ($value instanceof \DOMNode) {
            return [$value];
        }

        if ($value === null) {
            return [];
        }

        return [$value];
    }
}
