<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use DOMNode;
use DOMNodeList;

final class XPathValue
{
    /**
     * Equivalent of XPath 1.0 string() for a node-set: string value of the
     * first node in document order, or '' for an empty node-set.
     *
     * @param DOMNodeList<DOMNode>|array<int, DOMNode|scalar>|scalar|null $nodes
     */
    public static function stringValue(mixed $nodes): string
    {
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

                return (string) $node;
            }

            return '';
        }

        if ($nodes === null) {
            return '';
        }

        return (string) $nodes;
    }

    /**
     * Equivalent of XPath 1.0 boolean() for a value of any XPath type.
     *
     * Unlike PHP's boolean cast, a non-empty node-set and the string "0" are
     * both true. Only an empty node-set, an empty string and null are false.
     * Numeric zero is false as required by XPath 1.0.
     */
    public static function booleanValue(mixed $nodes): bool
    {
        if ($nodes instanceof DOMNodeList) {
            return $nodes->length > 0;
        }

        if (is_array($nodes)) {
            return count($nodes) > 0;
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

        if ($value === null || $value === '') {
            return [];
        }

        return [$value];
    }
}
