<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\Functions\CastableAsFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

final class CastableAsFunctionTest extends TestCase
{
    public function testIntegerCastability(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([CastableAsFunction::class]);

        $integer = $compiler->compile($parser->parse("'123' castable as xs:integer"), '$context');
        $decimal = $compiler->compile($parser->parse("'12.3' castable as xs:integer"), '$context');

        $this->assertTrue(eval('return ' . $integer . ';'));
        $this->assertFalse(eval('return ' . $decimal . ';'));
    }
}