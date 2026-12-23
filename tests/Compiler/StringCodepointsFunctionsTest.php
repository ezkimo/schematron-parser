<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\Functions\CodepointsToStringFunction;
use MMNewmedia\Schematron\Compiler\Functions\StringToCodepointsFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

final class StringCodepointsFunctionsTest extends TestCase
{
    public function testStringRoundTripsThroughCodepoints(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([
            CodepointsToStringFunction::class,
            StringToCodepointsFunction::class,
        ]);
        $php = $compiler->compile(
            $parser->parse("codepoints-to-string(string-to-codepoints('XRechnung ä'))"),
            '$context',
        );

        $this->assertSame('XRechnung ä', eval('return ' . $php . ';'));
    }
}