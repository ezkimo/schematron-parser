<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use MMNewmedia\Schematron\Ast\AbstractNode;
use MMNewmedia\Schematron\Ast\OperatorNode;
use MMNewmedia\Schematron\Ast\PathNode;
use MMNewmedia\Schematron\Ast\PathOperatorNode;
use MMNewmedia\Schematron\Ast\PredicateNode;
use MMNewmedia\Schematron\Parser\XPathAstParser;

final class ExpressionCompiler
{
    /**
     * @var array<string, \MMNewmedia\Schematron\Ast\AbstractNode>
     */
    protected array $astCache = [];

    /**
     * @var array<string, string>
     */
    protected array $phpCache = [];

    public function __construct(
        protected XPathAstParser $parser,
        protected XPathAstCompiler $compiler,
        protected ExpressionNormalizer $normalizer,
    ) {}

    /**
     * Compiles an XPath expression into executable PHP code.
     *
     * @param string $expression The XPath expression to compile
     * @param string $context    PHP expression for the context node (e.g. '$node')
     * @return string
     */
    public function compile(string $expression, string $context): string
    {
        // Normalize (e.g. remove whitespace, unify spellings)
        $normalizedExpression = $this->normalizer->normalize($expression);

        // Stable cache key (hash of the normalized expression)
        $key = $this->buildCacheKey($normalizedExpression . '|scalar|' . $context);

        // Check PHP code cache
        if (isset($this->phpCache[$key])) {
            return $this->phpCache[$key];
        }

        // AST cache - the parser only runs once to translate the expression into an AST
        if (! isset($this->astCache[$key])) {
            $this->astCache[$key] = $this->parser->parse($normalizedExpression);
        }

        // Compile the AST into executable PHP code
        $php = $this->compiler->compile($this->astCache[$key], $context);

        // Cache and return the result
        return $this->phpCache[$key] = $php;
    }

    /**
     * Compiles an XPath expression into a PHP expression that evaluates a node-set
     * (DOMNodeList or DOMNode[]) for the given context node.
     *
     * @param string $expression The XPath expression to compile
     * @param string $context    PHP expression for the context node (e.g. '$node')
     * @return string
     */
    public function compileNodeSet(string $expression, string $context): string
    {
        $normalizedExpression = $this->normalizer->normalize($expression);

        $key = $this->buildCacheKey($normalizedExpression . '|nodeset|' . $context);

        if (isset($this->phpCache[$key])) {
            return $this->phpCache[$key];
        }

        if (! isset($this->astCache[$key])) {
            $this->astCache[$key] = $this->parser->parse($normalizedExpression);
        }

        $php = $this->compiler->compileNodeSet($this->astCache[$key], $context);

        return $this->phpCache[$key] = $php;
    }

    public function compileBoolean(string $expression, string $context): string
    {
        $normalizedExpression = $this->normalizer->normalize($expression);
        $key = $this->buildCacheKey($normalizedExpression . '|boolean|' . $context);

        if (!isset($this->astCache[$key])) {
            $this->astCache[$key] = $this->parser->parse($normalizedExpression);
        }

        return $this->phpCache[$key] ??= $this->compiler->compileBoolean($this->astCache[$key], $context);
    }

    public function compileValue(string $expression, string $context): string
    {
        $normalizedExpression = $this->normalizer->normalize($expression);
        $key = $this->buildCacheKey($normalizedExpression . '|value|' . $context);

        if (!isset($this->astCache[$key])) {
            $this->astCache[$key] = $this->parser->parse($normalizedExpression);
        }

        return $this->phpCache[$key] ??= $this->compiler->compileValue($this->astCache[$key], $context);
    }

    public function compileContext(string $expression, string $context): string
    {
        $normalizedExpression = $this->normalizer->normalize($expression);
        $key = $this->buildCacheKey($normalizedExpression . '|context|' . $context);

        if (!isset($this->astCache[$key])) {
            $this->astCache[$key] = $this->asMatchPattern($this->parser->parse($normalizedExpression));
        }

        return $this->phpCache[$key] ??= $this->compiler->compileNodeSet($this->astCache[$key], $context);
    }

    private function asMatchPattern(AbstractNode $node): AbstractNode
    {
        if ($node instanceof OperatorNode && $node->operator === '|') {
            return new OperatorNode('|', $this->asMatchPattern($node->left), $this->asMatchPattern($node->right));
        }

        if ($node instanceof PredicateNode && $node->path instanceof OperatorNode && $node->path->operator === '|') {
            return new PredicateNode($this->asMatchPattern($node->path), $node->predicate);
        }

        $first = $node;
        while ($first instanceof PathOperatorNode) {
            $first = $first->left;
        }

        if ($first instanceof PathNode && $first->path === '') {
            return $node;
        }

        return new PathOperatorNode('//', new PathNode(''), $node);
    }

    /**
     * @param callable(list<AbstractNode>, string, XPathAstCompiler): string $compiler
     */
    public function registerUserFunction(string $name, callable $compiler): void
    {
        $this->compiler->registerUserFunction($name, $compiler);
        $this->clearCache();
    }

    public function clearUserFunctions(): void
    {
        $this->compiler->clearUserFunctions();
        $this->clearCache();
    }

    /** @param callable(list<AbstractNode>, string, XPathAstCompiler): string $compiler */
    public function registerDecimalUserFunction(string $name, callable $compiler): void
    {
        $this->compiler->registerDecimalUserFunction($name, $compiler);
        $this->clearCache();
    }

    /**
     * @param array<string, string> $bindings XPath variable name to PHP expression
     */
    public function compileWithVariableBindings(AbstractNode $node, string $context, array $bindings): string
    {
        return $this->compiler->compileWithVariableBindings($node, $context, $bindings);
    }

    /**
     * @param array<string, string> $bindings XPath variable name to PHP expression
     */
    public function compileExpressionWithVariableBindings(
        string $expression,
        string $context,
        array $bindings,
    ): string {
        $normalizedExpression = $this->normalizer->normalize($expression);
        return $this->compileWithVariableBindings(
            $this->parser->parse($normalizedExpression),
            $context,
            $bindings,
        );
    }

    /** @param array<string, string> $bindings XPath variable name to PHP expression */
    public function compileDecimalExpressionWithVariableBindings(
        string $expression,
        string $context,
        array $bindings,
    ): string {
        $normalizedExpression = $this->normalizer->normalize($expression);
        return $this->compiler->compileDecimalWithVariableBindings(
            $this->parser->parse($normalizedExpression),
            $context,
            $bindings,
        );
    }

    /**
     * Clear the cache (e.g. after changes to the Schematron file or on version upgrade)
     *
     * @return void
     */
    public function clearCache(): void
    {
        $this->astCache = [];
        $this->phpCache = [];
        $this->normalizer->clearCache();
    }

    /**
     * Builds a stable cache key for the given normalized expression
     *
     * @param string $normalizedExpression
     * @return string
     */
    protected function buildCacheKey(string $normalizedExpression): string
    {
        return hash('xxh3', $normalizedExpression);
    }
}