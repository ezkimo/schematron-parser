<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\ExpressionNormalizer;
use MMNewmedia\Schematron\Compiler\FunctionLoader;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

class CompileOperatorsTest extends TestCase
{
    public function testDecimalComparisonPreservesPrecisionAndArithmetic(): void
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__, 2) . '/src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();
        $compiler = new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler($functions),
            new ExpressionNormalizer(),
        );
        $document = new \DOMDocument();
        $document->loadXML('<root/>');
        $xpath = new \DOMXPath($document);
        $context = $document->documentElement;

        foreach ([
            "xs:decimal('2.48') = xs:decimal('2.75') - xs:decimal('0.275')" => false,
            "xs:decimal('2.48') != xs:decimal('2.75') - xs:decimal('0.275')" => true,
            "xs:decimal('2.475') = xs:decimal('2.75') - xs:decimal('0.275')" => true,
            "xs:decimal('0.3') = xs:decimal('0.1') + xs:decimal('0.2')" => true,
            "xs:decimal('0.3') != xs:decimal('0.1') + xs:decimal('0.2')" => false,
            "xs:decimal('100000000000000.01') = xs:decimal('100000000000000.00')" => false,
            "xs:decimal('0.00000000000000000001') = xs:decimal('0')" => false,
            "xs:decimal('0.06') = xs:decimal('0.2') * xs:decimal('0.3')" => true,
            "xs:decimal(missing) = xs:decimal('0')" => false,
            "xs:decimal(missing) != xs:decimal('0')" => false,
            "xs:decimal(missing) + xs:decimal('1') = xs:decimal('1')" => false,
            "xs:decimal(true()) = xs:decimal('1')" => true,
            "sum((0.1, 0.2)) = 0.3" => true,
            "avg((0.1, 0.2)) = 0.15" => true,
            "count(distinct-values((0.30, 0.3))) = 1" => true,
            "count(xs:decimal('0.2')) = 1" => true,
            "round(xs:decimal('-1.5')) = xs:decimal('-1')" => true,
            "string(xs:decimal('0.300')) = '0.3'" => true,
            "xs:decimal('9007199254740993') = number('9007199254740992')" => true,
            "xs:decimal('2') = (xs:decimal('1'), xs:decimal('2'))" => true,
            "xs:integer('900719925474099312345') > xs:integer('900719925474099312344')" => true,
            "xs:integer('900719925474099312345') + 1 = xs:integer('900719925474099312346')" => true,
            "count(xs:integer(missing)) = 0" => true,
            "xs:integer(true()) = 1" => true,
            "min((1, number('not-a-number'))) != 1" => true,
        ] as $expression => $expected) {
            $php = $compiler->compile($expression, '$context');
            $this->assertSame($expected, eval('return ' . $php . ';'), $expression);
        }
    }

    public function testCompilesDivOperator(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('10 div 2');
        $php = $compiler->compile($node, '$context');

        $this->assertSame(5.0, eval('return ' . $php . ';'));
    }

    public function testBooleanNodeComparisonsAndNanFollowXPath(): void
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__, 2) . '/src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();
        $compiler = new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler($functions),
            new ExpressionNormalizer(),
        );
        $document = new \DOMDocument();
        $document->loadXML('<root><item><flag>false</flag></item><item><flag>true</flag></item><item/></root>');
        $xpath = new \DOMXPath($document);
        $context = $document->documentElement;
        foreach ([
            'count(item[flag = false()]) = 1' => true,
            'count(item[flag = true()]) = 1' => true,
            "number('not-a-number') > 0" => false,
            "number('not-a-number') != 0" => true,
            "number('') = 0" => false,
        ] as $expression => $expected) {
            $this->assertSame($expected, eval('return ' . $compiler->compile($expression, '$context') . ';'), $expression);
        }

    }

    public function testExpressionCacheRespectsContextVariable(): void
    {
        $compiler = new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler([]),
            new ExpressionNormalizer(),
        );
        $document = new \DOMDocument();
        $document->loadXML('<root><a><item>one</item></a><b><item>two</item></b></root>');
        $xpath = new \DOMXPath($document);
        $a = $xpath->query('/root/a')->item(0);
        $b = $xpath->query('/root/b')->item(0);
        $compiler->compile('item', '$a');
        $compiler->compileNodeSet('item', '$a');
        $this->assertSame('two', eval('return ' . $compiler->compile('item', '$b') . ';'));
        $result = eval('return ' . $compiler->compileNodeSet('item', '$b') . ';');
        $this->assertInstanceOf(\DOMNodeList::class, $result);
        $this->assertSame('two', $result->item(0)->textContent);
    }

    public function testCompilesPlusOperator(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('1 + 2');
        $php = $compiler->compile($node, '$context');

        $this->assertSame(3.0, eval('return ' . $php . ';'));
    }

    public function testCompilesMinusOperator(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('2 - 1');
        $php = $compiler->compile($node, '$context');

        $this->assertSame(1.0, eval('return ' . $php . ';'));
    }

    public function testCompilesMultipleOperator(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('2 * 8');
        $php = $compiler->compile($node, '$context');

        $this->assertSame(16.0, eval('return ' . $php . ';'));
    }

    public function testCompileModulusOperator(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('4 mod 2');
        $php = $compiler->compile($node, '$context');

        $this->assertEquals(0, eval('return ' . $php . ';'));
    }
}