<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use DOMDocument;
use DOMXPath;
use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\ExpressionNormalizer;
use MMNewmedia\Schematron\Compiler\FunctionLoader;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for issue #20: quantified variables used inside path
 * steps and predicates compiled via compilePath()/compileStepFunctionScalar().
 */
final class CompileQuantifiedVariableInPathTest extends TestCase
{
    public function testVariableInPredicateOfExistsIsCompiledAndEvaluated(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "every \$rate in xs:decimal(cbc:Percent) satisfies ("
            . "exists(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/normalize-space(cbc:ID) = 'S']"
            . "[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]))";

        $php = $this->compiler()->compile($expression, '$context');

        $this->assertStringNotContainsString('Cannot convert node', $php);
        $this->assertTrue($this->evaluate($php, $xpath, $context));
    }

    public function testVariableInPredicateDetectsMismatchingRate(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "every \$rate in xs:decimal(cbc:Percent) satisfies ("
            . "exists(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/normalize-space(cbc:ID) = 'Z']"
            . "[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]))";

        $php = $this->compiler()->compile($expression, '$context');

        $this->assertFalse($this->evaluate($php, $xpath, $context));
    }

    public function testVariableInSumPathPredicateIsCompiledAndEvaluated(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "every \$rate in xs:decimal(cbc:Percent) satisfies ("
            . "xs:decimal(cac:TaxTotal/cbc:TaxableAmount) = "
            . "sum(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/normalize-space(cbc:ID) = 'S']"
            . "[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]"
            . "/xs:decimal(cbc:LineExtensionAmount)))";

        $php = $this->compiler()->compile($expression, '$context');

        $this->assertTrue($this->evaluate($php, $xpath, $context));
    }

    public function testVariableInPathStepFunctionScalarArgumentIsCompiledAndEvaluated(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "every \$Currency in cbc:DocumentCurrencyCode satisfies ("
            . "count(cac:TaxTotal/xs:decimal(cbc:TaxAmount[@currencyID = \$Currency])) = 1)";

        $php = $this->compiler()->compile($expression, '$context');

        $this->assertTrue($this->evaluate($php, $xpath, $context));
    }

    public function testVariableInPredicateOfForExpressionIsCompiledAndEvaluated(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "for \$rate in xs:decimal(cbc:Percent) return ("
            . "count(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]))";

        $php = $this->compiler()->compile($expression, '$context');
        $result = $this->evaluate($php, $xpath, $context);

        $this->assertEquals([1], array_map('intval', $result));
    }

    public function testSomeExpressionWithVariableInPredicateIsCompiledAndEvaluated(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $expression = "some \$rate in xs:decimal(cbc:Percent) satisfies ("
            . "exists(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]))";

        $php = $this->compiler()->compile($expression, '$context');

        $this->assertTrue($this->evaluate($php, $xpath, $context));
    }

    public function testQuantifiedExpressionCanAppearInSchematronContextPredicate(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root xmlns:ram="urn:test">'
            . '<ram:Payment><ram:TypeCode>49</ram:TypeCode></ram:Payment>'
            . '<ram:Payment><ram:TypeCode>75</ram:TypeCode></ram:Payment>'
            . '</root>');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:test');
        $context = $document->documentElement;

        $expression = "//ram:Payment[some \$code in tokenize('49 59', '\\s') satisfies normalize-space(ram:TypeCode) = \$code]";
        $php = $this->compiler()->compileNodeSet($expression, '$context');
        $matches = eval('return ' . $php . ';');

        $this->assertIsArray($matches);
        $this->assertCount(1, $matches);
        $match = $matches[0];
        $this->assertInstanceOf(\DOMNode::class, $match);
        $this->assertSame('49', $match->textContent);
    }

    public function testVariableFrameIsCleanedUpAfterEarlyReturn(): void
    {
        [$xpath, $context] = $this->ublFixture();
        $compiler = $this->compiler();

        $earlyExit = $compiler->compile(
            "some \$rate in xs:decimal(cbc:Percent) satisfies (\$rate = 19)",
            '$context'
        );
        $later = $compiler->compile(
            "every \$rate in xs:decimal(cbc:Percent) satisfies ("
            . "exists(//cac:InvoiceLine[cac:Item/cac:ClassifiedTaxCategory/xs:decimal(cbc:Percent) = \$rate]))",
            '$context'
        );

        $this->assertTrue($this->evaluate($earlyExit, $xpath, $context));
        $this->assertTrue($this->evaluate($later, $xpath, $context));
        $this->assertNull(\MMNewmedia\Schematron\Compiler\XPathValue::variable('rate'));
    }

    public function testVariableBasedPathCompilesForRuntimeEvaluation(): void
    {
        $php = $this->compiler()->compile(
            "every \$rate in xs:decimal(cbc:Percent) satisfies (count(\$rate/cbc:Missing) = 0)",
            '$context'
        );

        $this->assertNotSame('', $php);
    }

    public function testQuantifiersAndForExpressionsPreserveNodeSequences(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><item><child>0</child></item><item><child>1</child></item></root>');
        $xpath = new DOMXPath($document);
        $context = $document->documentElement;
        $compiler = $this->compiler();
        foreach ([
            "every \$v in item/child satisfies \$v" => true,
            "some \$v in item satisfies '0'" => true,
            "count(for \$v in item return \$v/child) = 2" => true,
            "count(for \$v in item return xs:decimal(missing)) = 0" => true,
        ] as $expression => $expected) {
            $this->assertSame($expected, $this->evaluate($compiler->compile($expression, '$context'), $xpath, $context), $expression);
        }
    }

    private function compiler(): ExpressionCompiler
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__) . '/../src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();

        return new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler($functions),
            new ExpressionNormalizer(),
        );
    }

    private function evaluate(string $php, DOMXPath $xpath, \DOMNode $context): mixed
    {
        return eval('return ' . $php . ';');
    }

    /** @return array{DOMXPath, \DOMNode} */
    private function ublFixture(): array
    {
        $xml = <<<'XML'
        <root
            xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
            xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
          <cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>
          <cbc:Percent>19</cbc:Percent>
          <cac:InvoiceLine>
            <cbc:LineExtensionAmount>100.00</cbc:LineExtensionAmount>
            <cac:Item>
              <cac:ClassifiedTaxCategory>
                <cbc:ID>S</cbc:ID>
                <cbc:Percent>19</cbc:Percent>
              </cac:ClassifiedTaxCategory>
            </cac:Item>
          </cac:InvoiceLine>
          <cac:TaxTotal>
            <cbc:TaxableAmount>100.00</cbc:TaxableAmount>
            <cbc:TaxAmount currencyID="EUR">19.00</cbc:TaxAmount>
          </cac:TaxTotal>
        </root>
        XML;

        $document = new DOMDocument();
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        return [$xpath, $document->documentElement];
    }
}
