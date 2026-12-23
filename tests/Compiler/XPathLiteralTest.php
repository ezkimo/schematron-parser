<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\Functions\SubstringFunction;
use MMNewmedia\Schematron\Compiler\Functions\XsIntegerFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

final class XPathLiteralTest extends TestCase
{
    public function testDigitOnlyStringLiteralPreservesLeadingZeroes(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([SubstringFunction::class]);
        $php = $compiler->compile($parser->parse("substring('0246813579', 1, 3)"), '$context');

        $this->assertSame('024', eval('return ' . $php . ';'));
    }

    public function testLeadingZeroNumericLiteralGeneratesValidPhp(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);
        $php = $compiler->compile($parser->parse('024'), '$context');

        $this->assertSame(24, eval('return ' . $php . ';'));
    }

    public function testNumericLookingStringLiteralsKeepTheirTypeAndValue(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);

        foreach (['3.0', '380', '0002', '0'] as $value) {
            $php = $compiler->compile($parser->parse("'" . $value . "'"), '$context');
            $this->assertSame($value, eval('return ' . $php . ';'));
        }
    }

    public function testNumericLookingStringsRemainStringsInXPathPredicates(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);
        $document = new \DOMDocument();
        $document->loadXML('<root><item code="0002"/><item code="2"/></root>');
        $xpath = new \DOMXPath($document);
        $context = $document;

        $php = $compiler->compileNodeSet($parser->parse("/root/item[@code = '0002']"), '$context');
        $matches = eval('return ' . $php . ';');

        $this->assertInstanceOf(\DOMNodeList::class, $matches);
        $this->assertCount(1, $matches);
        $match = $matches->item(0);
        $this->assertInstanceOf(\DOMElement::class, $match);
        $this->assertSame('0002', $match->getAttribute('code'));
    }

    public function testStringSequenceComparisonsUseAllItemsWithoutNumericCoercion(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);

        foreach ([
            "'380' = ('326', '380', '381')" => true,
            "'0380' = ('326', '380')" => false,
            "'380' != ('380', '381')" => true,
            "'380' = ()" => false,
            "'' = ('', '380')" => true,
        ] as $expression => $expected) {
            $php = $compiler->compile($parser->parse($expression), '$context');
            $this->assertSame($expected, eval('return ' . $php . ';'), $expression);
        }
    }

    public function testIntegerRangeAndBooleanCast(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);

        foreach ([
            '1 to 3' => [1, 2, 3],
            '3 to 1' => [],
            "'true' cast as xs:boolean" => true,
            "'0' cast as xs:boolean" => false,
        ] as $expression => $expected) {
            $php = $compiler->compile($parser->parse($expression), '$context');
            $this->assertSame($expected, eval('return ' . $php . ';'), $expression);
        }
    }

    public function testIntegerCastAndModuloPreserveLargeValues(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([XsIntegerFunction::class]);

        foreach ([
            "xs:integer('370400440532013000131489') mod 97" => 1,
            "xs:integer('-370400440532013000131489') mod 97" => -1,
        ] as $expression => $expected) {
            $php = $compiler->compile($parser->parse($expression), '$context');
            $this->assertEquals($expected, eval('return ' . $php . ';'));
        }
    }

    public function testTwoArgumentSubstringUsesXPathOneBasedOffset(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([SubstringFunction::class]);
        $php = $compiler->compile($parser->parse("substring('abcdef', 2 + 1)"), '$context');

        $this->assertSame('cdef', eval('return ' . $php . ';'));
    }
}