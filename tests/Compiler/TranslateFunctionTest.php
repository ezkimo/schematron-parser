<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\Functions\TranslateFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

final class TranslateFunctionTest extends TestCase
{
    public function testMapsAndRemovesCharactersAccordingToXPathSemantics(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([TranslateFunction::class]);

        $mapped = $compiler->compile($parser->parse("translate('bar', 'abc', 'ABC')"), '$context');
        $removed = $compiler->compile($parser->parse("translate('bar', 'abc', 'B')"), '$context');

        $this->assertSame('BAr', eval('return ' . $mapped . ';'));
        $this->assertSame('Br', eval('return ' . $removed . ';'));
    }
}