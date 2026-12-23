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
use RuntimeException;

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

    public function testUnsupportedVariableInPathStillFailsLoudly(): void
    {
        $this->expectException(RuntimeException::class);

        $this->compiler()->compile(
            "every \$rate in xs:decimal(cbc:Percent) satisfies (count(\$rate/cbc:Missing) = 0)",
            '$context'
        );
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
