<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron\Compiler;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;

final class RulePrettyPrinter extends Standard
{
    /** @param Node[] $nodes */
    #[\Override]
    protected function pStmts(array $nodes, bool $indent = true): string
    {
        if ($indent) {
            $this->indent();
        }

        $result = '';
        $previous = null;
        foreach ($nodes as $node) {
            if ($previous !== null && (
                $node instanceof Stmt\ClassMethod
                || $previous instanceof Stmt\Declare_
                || ($previous instanceof Stmt\Use_ && !$node instanceof Stmt\Use_)
                || ($previous instanceof Stmt\If_ && $node instanceof Stmt\Return_)
            )) {
                $result .= $this->newline;
            }
            $result .= parent::pStmts([$node], false);
            $previous = $node;
        }

        if ($indent) {
            $this->outdent();
        }

        return $result;
    }

    #[\Override]
    protected function pStmt_Declare(Stmt\Declare_ $node): string
    {
        return 'declare(' . $this->pCommaSeparated($node->declares) . ')'
            . ($node->stmts !== null ? ' {' . $this->pStmts($node->stmts) . $this->nl . '}' : ';');
    }

    #[\Override]
    protected function pStmt_If(Stmt\If_ $node): string
    {
        return 'if (' . $this->controlExpression($node->cond) . ') {'
            . $this->pStmts($node->stmts) . $this->nl . '}'
            . ($node->elseifs ? ' ' . $this->pImplode($node->elseifs, ' ') : '')
            . ($node->else !== null ? ' ' . $this->p($node->else) : '');
    }

    #[\Override]
    protected function pStmt_ElseIf(Stmt\ElseIf_ $node): string
    {
        return 'elseif (' . $this->controlExpression($node->cond) . ') {'
            . $this->pStmts($node->stmts) . $this->nl . '}';
    }

    #[\Override]
    protected function pStmt_Foreach(Stmt\Foreach_ $node): string
    {
        $expression = $this->p($node->expr) . ' as '
            . ($node->keyVar !== null ? $this->p($node->keyVar) . ' => ' : '')
            . ($node->byRef ? '&' : '') . $this->p($node->valueVar);

        if (str_contains($expression, "\n") || strlen($expression) + $this->indentLevel + 10 > 120) {
            $this->indent();
            $expression = $this->nl . $this->p($node->expr) . ' as '
                . ($node->keyVar !== null ? $this->p($node->keyVar) . ' => ' : '')
                . ($node->byRef ? '&' : '') . $this->p($node->valueVar);
            $this->outdent();
            $expression .= $this->nl;
        }

        return 'foreach (' . $expression . ') {' . $this->pStmts($node->stmts) . $this->nl . '}';
    }

    #[\Override]
    protected function pExpr_Closure(Node\Expr\Closure $node): string
    {
        return $this->pAttrGroups($node->attrGroups, true)
            . $this->pStatic($node->static)
            . 'function ' . ($node->byRef ? '&' : '')
            . '(' . $this->pParams($node->params) . ')'
            . ($node->uses !== [] ? ' use (' . $this->pMaybeMultiline($node->uses, true) . ')' : '')
            . ($node->returnType !== null ? ': ' . $this->p($node->returnType) : '')
            . ' {' . $this->pStmts($node->stmts) . $this->nl . '}';
    }

    #[\Override]
    protected function pInfixOp(
        string $class,
        Node $leftNode,
        string $operatorString,
        Node $rightNode,
        int $precedence,
        int $lhsPrecedence,
    ): string {
        if (
            in_array($class, [Node\Expr\BinaryOp\BooleanAnd::class, Node\Expr\BinaryOp\BooleanOr::class], true)
            && $rightNode->getEndFilePos() - $leftNode->getStartFilePos() > 60
        ) {
            [$opPrecedence, $leftPrecedence, $rightPrecedence] = $this->precedenceMap[$class];
            $parentheses = $opPrecedence >= $precedence;
            if ($parentheses) {
                $lhsPrecedence = self::MAX_PRECEDENCE;
            }
            $left = $this->p($leftNode, $leftPrecedence, $leftPrecedence);
            $this->indent();
            $separator = $this->nl . trim($operatorString) . ' ';
            $right = $this->p($rightNode, $rightPrecedence, $lhsPrecedence);
            $this->outdent();
            return ($parentheses ? '(' : '') . $left . $separator . $right . ($parentheses ? ')' : '');
        }

        return parent::pInfixOp($class, $leftNode, $operatorString, $rightNode, $precedence, $lhsPrecedence);
    }

    private function controlExpression(Node $node): string
    {
        $expression = $this->p($node);
        if (!str_contains($expression, "\n")) {
            return $expression;
        }

        $this->indent();
        $expression = $this->nl . $this->p($node);
        $this->outdent();
        return $expression . $this->nl;
    }

    /** @param Node[] $nodes */
    #[\Override]
    protected function pMaybeMultiline(array $nodes, bool $trailingComma = false): string
    {
        if ($nodes === []) {
            return '';
        }

        $width = 0;
        foreach ($nodes as $node) {
            if ($node === null) {
                $width += 2;
                continue;
            }
            $width += $node->getEndFilePos() - $node->getStartFilePos() + 3;
            if ($width > 60 || $node->getStartLine() !== $node->getEndLine() || $this->requiresMultiline($node)) {
                $width = 61;
                break;
            }
        }

        if (!$this->hasNodeWithComments($nodes) && $width <= 60) {
            return $this->pCommaSeparated($nodes);
        }

        return $this->pCommaSeparatedMultiline($nodes, $trailingComma) . $this->nl;
    }

    private function requiresMultiline(Node $node): bool
    {
        if ($node instanceof Node\Expr\Closure) {
            return true;
        }

        if (
            ($node instanceof Node\Expr\BinaryOp\BooleanAnd || $node instanceof Node\Expr\BinaryOp\BooleanOr)
            && $node->right->getEndFilePos() - $node->left->getStartFilePos() > 60
        ) {
            return true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            $children = $node->$name;
            if ($children instanceof Node && $this->requiresMultiline($children)) {
                return true;
            }
            if (is_array($children)) {
                foreach ($children as $child) {
                    if ($child instanceof Node && $this->requiresMultiline($child)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
