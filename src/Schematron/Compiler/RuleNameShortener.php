<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\NodeVisitorAbstract;

final class RuleNameShortener extends NodeVisitorAbstract
{
    private const NAMES = [
        'MMNewmedia\Schematron\Compiler\XPathValue' => 'XPathValue',
        'MMNewmedia\Schematron\Compiler\XPathDecimal' => 'XPathDecimal',
        'MMNewmedia\Schematron\Compiler\XPathGlobalVariables' => 'XPathGlobalVariables',
        'MMNewmedia\Schematron\Compiler\XsltFunctionRegistry' => 'XsltFunctionRegistry',
    ];

    /** @var array<string, string> */
    private array $used = [];

    #[\Override]
    public function enterNode(Node $node): ?Node
    {
        if (!$node instanceof Name\FullyQualified) {
            return null;
        }

        $name = $node->toString();
        if (!isset(self::NAMES[$name])) {
            return null;
        }
        $this->used[$name] = self::NAMES[$name];
        return new Name(self::NAMES[$name], $node->getAttributes());
    }

    /** @return array<string, string> */
    public function usedNames(): array
    {
        return $this->used;
    }
}
