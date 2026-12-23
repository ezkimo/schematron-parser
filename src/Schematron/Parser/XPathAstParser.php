<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Parser;

use MMNewmedia\Schematron\Ast\AbstractNode;
use MMNewmedia\Schematron\Ast\AttributeNode;
use MMNewmedia\Schematron\Ast\AxisNode;
use MMNewmedia\Schematron\Ast\FunctionNode;
use MMNewmedia\Schematron\Ast\ForExpressionNode;
use MMNewmedia\Schematron\Ast\LiteralNode;
use MMNewmedia\Schematron\Ast\NodeTestNode;
use MMNewmedia\Schematron\Ast\OperatorNode;
use MMNewmedia\Schematron\Ast\PathNode;
use MMNewmedia\Schematron\Ast\PathOperatorNode;
use MMNewmedia\Schematron\Ast\PredicateNode;
use MMNewmedia\Schematron\Ast\QuantifiedNode;
use MMNewmedia\Schematron\Ast\SequenceNode;
use MMNewmedia\Schematron\Ast\VariableNode;
use MMNewmedia\Schematron\Ast\XPathTokenizer;
use RuntimeException;

class XPathAstParser
{
    public function __construct(
        private XPathTokenizer $tokenizer
    ) {}

    public function parse(string $expression): AbstractNode
    {
        $tokens = $this->tokenizer->tokenize($expression);
        $node = $this->parseExpression($tokens);
        if (count($tokens) > 0) {
            throw new RuntimeException(sprintf('Unexpected token: %s', $tokens[0]['value'] ?? $tokens[0]['type']));
        }
        return $node;
    }

    protected function parseExpression(array &$tokens): AbstractNode
    {
        return $this->parseQuantified($tokens);
    }

    protected function parseQuantified(array &$tokens): AbstractNode
    {
        $token = $tokens[0] ?? null;
        if ($token === null || $token['type'] !== 'NAME' || !in_array($token['value'], ['every', 'some'], true)) {
            return $this->parseFor($tokens);
        }

        $quantifier = array_shift($tokens)['value'];
        $bindings = $this->parseBindings($tokens, $quantifier, 'satisfies');

        $satisfiesToken = array_shift($tokens);
        if (($satisfiesToken['type'] ?? null) !== 'NAME' || $satisfiesToken['value'] !== 'satisfies') {
            throw new RuntimeException(sprintf('Expected "satisfies" in %s expression', $quantifier));
        }

        $satisfies = $this->parseExpression($tokens);

        $node = $satisfies;
        for ($i = count($bindings) - 1; $i >= 0; $i--) {
            $node = new \MMNewmedia\Schematron\Ast\QuantifiedNode(
                $quantifier,
                $bindings[$i]['variable'],
                $bindings[$i]['in'],
                $node
            );
        }

        return $node;
    }

    protected function parseFor(array &$tokens): AbstractNode
    {
        $token = $tokens[0] ?? null;
        if ($token === null || $token['type'] !== 'NAME' || $token['value'] !== 'for') {
            return $this->parseOr($tokens);
        }

        array_shift($tokens); // for
        $bindings = $this->parseBindings($tokens, 'for', 'return');

        $returnToken = array_shift($tokens);
        if (($returnToken['type'] ?? null) !== 'NAME' || $returnToken['value'] !== 'return') {
            throw new RuntimeException('Expected "return" in for expression');
        }

        $return = $this->parseExpression($tokens);

        $node = $return;
        for ($i = count($bindings) - 1; $i >= 0; $i--) {
            $node = new \MMNewmedia\Schematron\Ast\ForExpressionNode(
                $bindings[$i]['variable'],
                $bindings[$i]['in'],
                $node
            );
        }

        return $node;
    }

    /**
     * Parses one or more comma-separated "$var in <expr>" bindings.
     *
     * @param array<int, array{type:string,value:string}> $tokens
     * @return list<array{variable:string,in:AbstractNode}>
     */
    protected function parseBindings(array &$tokens, string $keyword, string $terminator): array
    {
        $bindings = [];

        do {
            $varToken = array_shift($tokens);
            if (($varToken['type'] ?? null) !== 'VARIABLE') {
                throw new RuntimeException(sprintf('Expected variable after %s', $keyword));
            }

            $inToken = array_shift($tokens);
            if (($inToken['type'] ?? null) !== 'NAME' || $inToken['value'] !== 'in') {
                throw new RuntimeException(sprintf('Expected "in" in %s expression', $keyword));
            }

            [$inTokens, $tokens] = $this->splitBindingSequence($tokens, $terminator);
            $bindings[] = [
                'variable' => $varToken['value'],
                'in' => $this->parseSubExpression($inTokens),
            ];
        } while ($this->nextIsComma($tokens) && array_shift($tokens) !== null);

        return $bindings;
    }

    /**
     * Splits tokens at the top-level terminator keyword or comma that ends the
     * current binding sequence (for multi-binding quantified/for expressions).
     *
     * @param array<int, array{type:string,value:string}> $tokens
     * @return array{0: array<int, array{type:string,value:string}>, 1: array<int, array{type:string,value:string}>}
     */
    protected function splitBindingSequence(array $tokens, string $terminator): array
    {
        $depthParen = 0;
        $depthBracket = 0;

        foreach ($tokens as $index => $token) {
            $type = $token['type'] ?? null;
            $value = $token['value'] ?? null;

            if ($type === 'CHAR' && $value === '(') { $depthParen++; continue; }
            if ($type === 'CHAR' && $value === ')') { $depthParen--; continue; }
            if ($type === 'PRED_OPEN') { $depthBracket++; continue; }
            if ($type === 'PRED_CLOSE') { $depthBracket--; continue; }

            if ($depthParen !== 0 || $depthBracket !== 0) {
                continue;
            }

            if (($type === 'NAME' && $value === $terminator) || $this->isCommaToken($token)) {
                return [array_slice($tokens, 0, $index), array_slice($tokens, $index)];
            }
        }

        return [$tokens, []];
    }

    protected function isCommaToken(array $token): bool
    {
        return ($token['type'] ?? null) === 'CHAR' && ($token['value'] ?? null) === ',';
    }

    protected function parseSubExpression(array $tokens): AbstractNode
    {
        $node = $this->parseExpression($tokens);
        if (count($tokens) > 0) {
            throw new RuntimeException(sprintf('Unexpected token: %s', $tokens[0]['value'] ?? $tokens[0]['type']));
        }

        return $node;
    }

    // ─────────────────────────────────────────────
    // Operator-Priorität: or → and → comparison → additive → multiplicative → primary
    // ─────────────────────────────────────────────

    protected function parseOr(array &$tokens): AbstractNode
    {
        $node = $this->parseAnd($tokens);

        while ($this->nextIsOp($tokens, 'or')) {
            array_shift($tokens); // 'or'
            $right = $this->parseAnd($tokens);
            $node = new OperatorNode('or', $node, $right);
        }

        return $node;
    }

    protected function parseAnd(array &$tokens): AbstractNode
    {
        $node = $this->parseComparison($tokens);

        while ($this->nextIsOp($tokens, 'and')) {
            array_shift($tokens); // 'and'
            $right = $this->parseComparison($tokens);
            $node = new OperatorNode('and', $node, $right);
        }

        return $node;
    }

    protected function parseComparison(array &$tokens): AbstractNode
    {
        $node = $this->parseUnion($tokens);

        while (
            $this->nextIsCastableAs($tokens)
            || $this->nextIsCastAs($tokens)
            || $this->nextIsComparisonOp($tokens)
            || $this->nextIsValueComparisonName($tokens)
        ) {
            if ($this->nextIsCastableAs($tokens) || $this->nextIsCastAs($tokens)) {
                $castable = $this->nextIsCastableAs($tokens);
                array_shift($tokens);
                array_shift($tokens);
                $type = array_shift($tokens);
                if (($type['type'] ?? null) !== 'NAME') {
                    throw new RuntimeException('Expected a type name after cast');
                }

                $node = new FunctionNode($castable ? 'castable-as:' . $type['value'] : $type['value'], [$node]);
                continue;
            }

            $op = array_shift($tokens); // =, !=, <, >, <=, >=, le, ge, lt, gt, eq, ne
            $operator = match ($op['value']) {
                'le' => '<=',
                'ge' => '>=',
                'lt' => '<',
                'gt' => '>',
                'eq' => '=',
                'ne' => '!=',
                default => $op['value'],
            };
            $right = $this->parseUnion($tokens);

            $node = new OperatorNode($operator, $node, $right);
        }
        return $node;
    }

    protected function parseUnion(array &$tokens): AbstractNode
    {
        $node = $this->parseRange($tokens);

        while (isset($tokens[0]) && $tokens[0]['type'] === 'CHAR' && $tokens[0]['value'] === '|') {
            array_shift($tokens);
            $node = new OperatorNode('|', $node, $this->parseRange($tokens));
        }

        return $node;
    }

    protected function parseRange(array &$tokens): AbstractNode
    {
        $node = $this->parseAdditive($tokens);
        if (($tokens[0]['type'] ?? null) === 'NAME' && $tokens[0]['value'] === 'to') {
            array_shift($tokens);
            return new OperatorNode('to', $node, $this->parseAdditive($tokens));
        }

        return $node;
    }

    protected function parseAdditive(array &$tokens): AbstractNode
    {
        $node = $this->parseMultiplicative($tokens);

        while ($this->nextIsOp($tokens, '+') || $this->nextIsOp($tokens, '-')) {
            $op = array_shift($tokens);
            $right = $this->parseMultiplicative($tokens);
            $node = new OperatorNode($op['value'], $node, $right);
        }

        return $node;
    }

    protected function parseMultiplicative(array &$tokens): AbstractNode
    {
        $node = $this->parsePath($tokens);

        while (
            $this->nextIsOp($tokens, '*') ||
            $this->nextIsOp($tokens, 'div') ||
            $this->nextIsOp($tokens, 'mod')
        ) {
            $op = array_shift($tokens);
            $right = $this->parsePrimary($tokens);
            $node = new OperatorNode($op['value'], $node, $right);
        }

        return $node;
    }

    protected function parsePrimary(array &$tokens): AbstractNode
    {
        $token = array_shift($tokens);

        // String-Literal
        if ($token['type'] === 'STRING') {
            $node = new LiteralNode($token['value']);
            return $this->parsePredicates($node, $tokens);
        }

        // Zahlen
        elseif ($token['type'] === 'NUMBER') {
            $node = new LiteralNode($token['value'], isNumeric: true);
            return $this->parsePredicates($node, $tokens);
        }

        // Variable: $name
        elseif ($token['type'] === 'VARIABLE') {
            $node = new VariableNode($token['value']);
            return $this->parsePredicates($node, $tokens);
        }

        // Attribut: @foo
        elseif ($token['type'] === 'ATTR') {
            $next = array_shift($tokens);
            if ($next['type'] !== 'NAME') {
                throw new RuntimeException("Expected attribute name after @");
            }
            $node = new AttributeNode($next['value']);
            return $this->parsePredicates($node, $tokens);
        }

        // Gruppierter Ausdruck: (expression), including quantified/for.
        elseif ($token['type'] === 'CHAR' && $token['value'] === '(') {
            $items = [];
            if (!$this->nextIsCloseParen($tokens)) {
                $items[] = $this->parseExpression($tokens);
                while ($this->nextIsComma($tokens)) {
                    array_shift($tokens);
                    $items[] = $this->parseExpression($tokens);
                }
            }

            if (!$this->nextIsCloseParen($tokens)) {
                throw new RuntimeException(sprintf(
                    'Expected closing parenthesis, found: %s',
                    $tokens[0]['value'] ?? 'end of expression',
                ));
            }

            array_shift($tokens); // ')'
            $node = count($items) === 1 ? $items[0] : new SequenceNode($items);
            return $this->parsePredicates($node, $tokens);
        }

        // Parent Axis: .. / Self Axis: .
        elseif ($token['type'] === 'AXIS') {
            $node = null;
            if ($token['value'] === '.') {
                $node = new AxisNode('self');
            }

            if ($token['value'] === '..') {
                $node = new AxisNode('parent');
            }

            if ($node instanceof AxisNode) {
                if ($this->nextIsPathOperator($tokens) === true) {
                    $operator = array_shift($tokens)['value'];
                    $right = $this->parsePrimary($tokens);
                    $node = new PathOperatorNode($operator, $node, $right);
                }

                return $this->parsePredicates($node, $tokens);
            }
        }

        // Wildcard path step: *
        elseif ($token['type'] === 'OP' && $token['value'] === '*') {
            $node = new PathNode('*');
            return $this->parsePredicates($node, $tokens);
        }

        // XPath 2.0 conditional expression: if (condition) then value else value
        elseif ($token['type'] === 'NAME' && $token['value'] === 'if') {
            $node = $this->parseIfThenElse($tokens);
            return $this->parsePredicates($node, $tokens);
        }

        // Root Path: /
        if ($token['type'] === 'PATH' && $token['value'] === '/') {

            // Ein Root-Pfad ist ein leerer linker Kontext
            $left = new PathNode('');

            // rechter Teil ist ein normaler Pfad
            $right = null;

            if ($this->nextIsPathOperator($tokens) || $this->isPathStepToken($tokens)) {
                $right = $this->parsePrimary($tokens);
            }

            // Wenn kein rechter Teil existiert, ist es einfach "/"
            if ($right === null) {
                return new PathNode('/');
            }

            // ansonsten: /foo → PathOperatorNode('/', '', foo)
            $node = new PathOperatorNode('/', $left, $right);

            return $this->parsePredicates($node, $tokens);
        }


        // Descendant-or-self: //
        if ($token['type'] === 'PATH' && $token['value'] === '//') {

            // linker Teil ist IMMER leer
            $left = new PathNode('');

            // rechter Teil ist ein normaler Pfad
            $right = $this->parsePrimary($tokens);

            $node = new PathOperatorNode('//', $left, $right);

            return $this->parsePredicates($node, $tokens);
        }

        // NAME => Pfad, Funktion, Achse, Node-Test
        if ($token['type'] === 'NAME') {
            $node = $this->parsePathOrName($token, $tokens);
            return $this->parsePredicates($node, $tokens);
        }

        throw new RuntimeException(sprintf(
            "Unexpected token: %s",
            $token['type'],
        ));
    }

    protected function parseIfThenElse(array &$tokens): FunctionNode
    {
        if (!$this->nextIsOpenParen($tokens)) {
            throw new RuntimeException('Expected "(" after if');
        }
        array_shift($tokens);

        $condition = $this->parseExpression($tokens);
        if (!$this->nextIsCloseParen($tokens)) {
            throw new RuntimeException('Expected ")" after if condition');
        }
        array_shift($tokens);

        $thenToken = array_shift($tokens);
        if (($thenToken['type'] ?? null) !== 'NAME' || $thenToken['value'] !== 'then') {
            throw new RuntimeException('Expected "then" in if expression');
        }

        $then = $this->parseExpression($tokens);
        $elseToken = array_shift($tokens);
        if (($elseToken['type'] ?? null) !== 'NAME' || $elseToken['value'] !== 'else') {
            throw new RuntimeException('Expected "else" in if expression');
        }

        $else = $this->parseExpression($tokens);

        return new FunctionNode('if', [$condition, $then, $else]);
    }

    protected function parsePath(array &$tokens): AbstractNode
    {
        $node = $this->parsePrimary($tokens);

        while ($this->nextIsPathOperator($tokens)) {
            $operator = array_shift($tokens)['value']; // '/' oder '//'
            $right = $this->parsePrimary($tokens);

            $node = new PathOperatorNode($operator, $node, $right);
        }

        return $node;
    }

    private function parsePathOrName(array $firstToken, array &$tokens): AbstractNode
    {
        $name = $firstToken['value'];

        // Axis: child::ram:ClassCode
        if ($this->nextIsAxisSeparator($tokens) === true) {
            array_shift($tokens); // '::'
            $nameToken = array_shift($tokens);
            if ($nameToken['type'] !== 'NAME') {
                throw new RuntimeException("Expected node name after axis::");
            }
            $axisNodeName = $nameToken['value'];
            if ($this->nextIsNodeTest($axisNodeName, $tokens)) {
                array_shift($tokens);
                array_shift($tokens);
                $axisNodeName .= '()';
            }
            return new AxisNode($name, $axisNodeName);
        }

        // Namespaced wildcard node test: ram:*
        // Only treat NAME + '*' as a wildcard when NAME is a bare namespace
        // prefix (e.g. "ram:"), not a fully qualified element name, so that
        // "ram:ChargeTotalAmount * 10" keeps the '*' as a multiplication operator.
        if (str_ends_with($name, ':') && $this->nextIsOp($tokens, '*') === true) {
            array_shift($tokens); // '*'
            return new PathNode($name . '*');
        }

        // Node-Test: text(), node(), comment() – optional, wenn du sie speziell behandeln willst
        if ($this->nextIsNodeTest($name, $tokens) === true) {
            array_shift($tokens); // '('
            array_shift($tokens); // ')'
            return new NodeTestNode($name);
        }

        // Funktionsaufruf: normalize-space(...)
        if ($this->nextIsOpenParen($tokens) === true) {
            return $this->parseFunctionCall($name, $tokens);
        }

        // Normaler Pfadname
        return new PathNode($name);
    }

    protected function parseFunctionCall(string $name, array &$tokens): AbstractNode
    {
        array_shift($tokens); // '('

        $args = [];
        while ($this->nextIsCloseParen($tokens) === false) {
            $args[] = $this->nextIsQuantifierKeyword($tokens)
                ? $this->parseExpression($tokens)
                : $this->parseOr($tokens);

            if ($this->nextIsComma($tokens)) {
                array_shift($tokens); // ','
            }
        }

        array_shift($tokens); // ')'

        return new FunctionNode($name, $args);
    }

    protected function nextIsOp(array $tokens, string $value): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'OP'
            && $tokens[0]['value'] === $value;
    }

    protected function nextIsComparisonOp(array $tokens): bool
    {
        if (! isset($tokens[0]) || $tokens[0]['type'] !== 'OP') {
            return false;
        }

        return in_array($tokens[0]['value'], ['=', '!=', '<', '>', '<=', '>='], true);
    }

    protected function nextIsQuantifierKeyword(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'NAME'
            && in_array($tokens[0]['value'], ['for', 'every', 'some'], true);
    }

    protected function nextIsValueComparisonName(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'NAME'
            && in_array($tokens[0]['value'], ['le', 'ge', 'lt', 'gt', 'eq', 'ne'], true);
    }

    protected function nextIsCastableAs(array $tokens): bool
    {
        return isset($tokens[0], $tokens[1])
            && $tokens[0]['type'] === 'NAME'
            && $tokens[0]['value'] === 'castable'
            && $tokens[1]['type'] === 'NAME'
            && $tokens[1]['value'] === 'as';
    }

    protected function nextIsCastAs(array $tokens): bool
    {
        return isset($tokens[0], $tokens[1])
            && $tokens[0]['type'] === 'NAME'
            && $tokens[0]['value'] === 'cast'
            && $tokens[1]['type'] === 'NAME'
            && $tokens[1]['value'] === 'as';
    }

    protected function nextIsOpenParen(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'CHAR'
            && $tokens[0]['value'] === '(';
    }

    protected function nextIsCloseParen(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'CHAR'
            && $tokens[0]['value'] === ')';
    }

    protected function nextIsComma(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'CHAR'
            && $tokens[0]['value'] === ',';
    }

    protected function nextIsPredicateOpen(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'PRED_OPEN';
    }

    protected function nextIsPredicateClose(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'PRED_CLOSE';
    }

    protected function nextIsAxisSeparator(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'AXIS_SEP';
    }

    protected function nextIsNodeTest(string $name, array $tokens): bool
    {
        $nodeTests = ['text', 'node', 'comment', 'processing-instruction'];

        return in_array($name, $nodeTests, true)
            && isset($tokens[0])
            && $tokens[0]['type'] === 'CHAR'
            && $tokens[0]['value'] === '('
            && isset($tokens[1])
            && $tokens[1]['type'] === 'CHAR'
            && $tokens[1]['value'] === ')';
    }

    protected function nextIsPathOperator(array $tokens): bool
    {
        return isset($tokens[0])
            && $tokens[0]['type'] === 'PATH'
            && ($tokens[0]['value'] === '/' || $tokens[0]['value'] === '//');
    }

    protected function isPathStepToken(array $tokens): bool
    {
        if (!isset($tokens[0])) {
            return false;
        }

        return $tokens[0]['type'] === 'NAME'
            || ($tokens[0]['type'] === 'OP' && $tokens[0]['value'] === '*');
    }

    protected function parsePredicates(AbstractNode $node, array &$tokens): AbstractNode
    {
        while ($this->nextIsPredicateOpen($tokens)) {
            array_shift($tokens); // '['
            $predicateExpr = $this->nextIsQuantifierKeyword($tokens)
                ? $this->parseExpression($tokens)
                : $this->parseOr($tokens);

            if (!$this->nextIsPredicateClose($tokens)) {
                throw new RuntimeException("Missing closing ] in predicate");
            }

            array_shift($tokens); // ']'

            $node = new PredicateNode($node, $predicateExpr);
        }

        return $node;
    }
}
