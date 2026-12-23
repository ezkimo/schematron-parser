<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

class CompileSelfAxisTest extends TestCase
{
    public function testCompilesSelfAxisToContext(): void
    {
        $tokenizer = new XPathTokenizer();
        $parser = new XPathAstParser($tokenizer);
        $compiler = new XPathAstCompiler([]);

        $node = $parser->parse('.');
        $php = $compiler->compile($node, '$context');

        $this->assertSame(
            "\$xpath->evaluate(\"string(.)\", \$context)",
            $php
        );
    }

    public function testPredicatesOnAbbreviatedAxesExecute(): void
    {
        $document = new \DOMDocument();
        $document->loadXML('<root mime="application/xml"><child/></root>');
        $xpath = new \DOMXPath($document);
        $context = $document->documentElement;
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);
        $self = eval('return ' . $compiler->compileNodeSet($parser->parse(".[@mime = 'application/xml']"), '$context') . ';');
        $this->assertCount(1, $self);
        $context = $xpath->query('/root/child')->item(0);
        $parent = eval('return ' . $compiler->compileNodeSet($parser->parse("..[@mime = 'application/xml']"), '$context') . ';');
        $this->assertCount(1, $parent);
    }
}