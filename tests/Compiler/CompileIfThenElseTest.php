<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use DOMDocument;
use DOMXPath;
use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Ast\VariableNode;
use MMNewmedia\Schematron\Ast\OperatorNode;
use MMNewmedia\Schematron\Ast\AxisNode;
use MMNewmedia\Schematron\Compiler\Functions\TokenizeFunction;
use MMNewmedia\Schematron\Compiler\Functions\NormalizeSpaceFunction;
use MMNewmedia\Schematron\Compiler\Functions\StartsWithFunction;
use MMNewmedia\Schematron\Compiler\Functions\SumFunction;
use MMNewmedia\Schematron\Compiler\Functions\XsDecimalFunction;
use MMNewmedia\Schematron\Compiler\Functions\IfThenElseFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Compiler\XPathVariableName;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompileIfThenElseTest extends TestCase
{
    public function testHyphenatedSchematronVariablesArePreservedAndNormalized(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse('$XR-MAJOR-MINOR-VERSION');

        $this->assertInstanceOf(VariableNode::class, $node);
        $this->assertSame('XR-MAJOR-MINOR-VERSION', $node->name);
        $this->assertStringContainsString(
            XPathVariableName::toPhp('XR-MAJOR-MINOR-VERSION'),
            (new XPathAstCompiler([]))->compile($node, '$context'),
        );
    }

    public function testPathUnionCompilesToCombinedNodeSet(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><first/><second/><third/></root>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;

        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse('/root/third | /root/first | /root/first');
        $this->assertInstanceOf(OperatorNode::class, $node);
        $php = (new XPathAstCompiler([]))->compile($node, '$context');
        $result = eval('return ' . $php . ';');
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertSame(['first', 'third'], array_map(static fn(\DOMNode $node): string => $node->nodeName, $result));
    }

    public function testUnionInsidePathStepIsEvaluatedWithoutInvalidXpath(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root xmlns:cac="urn:aggregate" xmlns:cbc="urn:basic">'
            . '<cac:InvoiceLine><cbc:Amount>2</cbc:Amount></cac:InvoiceLine>'
            . '<cac:CreditNoteLine><cbc:Amount>3</cbc:Amount></cac:CreditNoteLine>'
            . '<cac:LegalMonetaryTotal/>'
            . '</root>');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('cac', 'urn:aggregate');
        $xpath->registerNamespace('cbc', 'urn:basic');
        $context = $xpath->query('/root/cac:LegalMonetaryTotal')->item(0);

        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse('sum(//(cac:InvoiceLine|cac:CreditNoteLine)/xs:decimal(cbc:Amount))');
        $compiler = new XPathAstCompiler([SumFunction::class, XsDecimalFunction::class]);

        $this->assertSame(5.0, eval('return ' . $compiler->compile($node, '$context') . ';'));
    }

    public function testVariablePathRemovesDuplicateNodes(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><branch><leaf/></branch></root>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;
        $selected = $xpath->query('/root | /root/branch');
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([]);
        $result = eval('return ' . $compiler->compileNodeSet($parser->parse('$selected//leaf'), '$context') . ';');
        $this->assertCount(1, $result);
    }

    public function testFunctionSequencesCanBeCompiledAsNodeSets(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root/>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;

        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse("tokenize('one two', ' ')");
        $compiler = new XPathAstCompiler([TokenizeFunction::class]);

        $php = $compiler->compileNodeSet($node, '$context');

        $this->assertSame(['one', 'two'], eval('return ' . $php . ';'));
    }

    public function testAxisNodeTestsKeepTheirParentheses(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse('parent::node()');

        $this->assertInstanceOf(AxisNode::class, $node);
        $compiled = (new XPathAstCompiler([]))->compileNodeSet($node, '$context');
        $this->assertStringContainsString('parent::node()', $compiled);
    }

    public function testSelfAxisUsesScalarContextForTokenizedSequences(): void
    {
        $parser = new XPathAstParser(new XPathTokenizer());
        $node = $parser->parse("starts-with(normalize-space(.), '#')");
        $compiler = new XPathAstCompiler([NormalizeSpaceFunction::class, StartsWithFunction::class]);
        $context = '#SKONTO#';
        $xpath = new DOMXPath(new DOMDocument());

        $this->assertTrue(eval('return ' . $compiler->compile($node, '$context') . ';'));
    }

    public static function normalizeSpaceExpressions(): array
    {
        return [
            'first of multiple path nodes' => ['normalize-space(value)', 'one two'],
            'missing path' => ['normalize-space(missing)', ''],
            'literal' => ["normalize-space('  one   two  ')", 'one two'],
            'boolean' => ['normalize-space(false())', 'false'],
            'default context' => ['normalize-space()', 'one two'],
            'non-XML whitespace' => ['normalize-space($input)', "\vone\f two\0"],
        ];
    }

    #[DataProvider('normalizeSpaceExpressions')]
    public function testNormalizeSpaceCompilesAndExecutes(string $expression, string $expected): void
    {
        $document = new DOMDocument();
        $document->loadXML("<root><value>  one \t two  </value><value>ignored</value></root>");
        $xpath = new DOMXPath($document);
        $context = $xpath->query('/root/value')->item(0);
        if ($expression !== 'normalize-space()') {
            $context = $document->documentElement;
        }
        $input = " \vone\f  two\0 ";
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([
            NormalizeSpaceFunction::class,
            \MMNewmedia\Schematron\Compiler\Functions\FalseFunction::class,
        ]);

        $this->assertSame($expected, eval('return ' . $compiler->compile($parser->parse($expression), '$context') . ';'));
    }

    public function testNormalizeSpaceRejectsTooManyArguments(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('normalize-space expects zero or one argument, received: 2');
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([NormalizeSpaceFunction::class]);
        $compiler->compile($parser->parse("normalize-space('a', 'b')"), '$context');
    }

    public function testConditionalUsesXPathBooleanSemanticsForItsCondition(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><present>0</present></root>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;

        $compiler = new XPathAstCompiler([IfThenElseFunction::class]);
        $parser = new XPathAstParser(new XPathTokenizer());
        $php = $compiler->compile($parser->parse("if (present) then 'yes' else 'no'"), '$context');

        $this->assertSame('yes', eval('return ' . $php . ';'));
        $this->assertSame(
            'no',
            eval('return ' . $compiler->compile($parser->parse("if (missing) then 'yes' else 'no'"), '$context') . ';'),
        );
    }

    public function testConditionalPreservesSelectedNodeSequence(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><value unit="EA">5</value></root>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;
        $parser = new XPathAstParser(new XPathTokenizer());
        $compiler = new XPathAstCompiler([IfThenElseFunction::class]);
        $quantity = eval('return ' . $compiler->compile($parser->parse('if (value) then value else missing'), '$context') . ';');
        $result = eval('return ' . $compiler->compileNodeSet($parser->parse('$quantity/@unit'), '$context') . ';');
        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertInstanceOf(\DOMNode::class, $result[0]);
        $this->assertSame('EA', $result[0]->nodeValue);
    }
}