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

final class CompileQuantifiedExpressionTest extends TestCase
{
    public function testEveryExpressionCompilesAndEvaluatesFalseNegativeCase(): void
    {
        [$xpath, $context] = $this->vatFixture('S', '19', '999999');
        $php = $this->compiler()->compile(
            "every \$rate in ram:RateApplicablePercent/xs:decimal(.) satisfies (ram:BasisAmount = 999999)",
            '$context'
        );

        $this->assertStringNotContainsString('string(every)', $php);
        $this->assertStringNotContainsString('string(for)', $php);
        $this->assertTrue(eval('return ' . $php . ';'));
    }

    public function testEveryExpressionDetectsInvalidAmount(): void
    {
        [$xpath, $context] = $this->vatFixture('S', '19', '999999');
        $php = $this->compiler()->compile(
            "every \$rate in ram:RateApplicablePercent/xs:decimal(.) satisfies (ram:BasisAmount = 100)",
            '$context'
        );

        $this->assertFalse(eval('return ' . $php . ';'));
    }

    public function testEveryOverEmptySequenceReturnsTrue(): void
    {
        [$xpath, $context] = $this->vatFixture('S', '19', '999999');
        $php = $this->compiler()->compile(
            "every \$x in ram:Missing/xs:decimal(.) satisfies (\$x = 1)",
            '$context'
        );

        $this->assertTrue(eval('return ' . $php . ';'));
    }

    public function testSomeExpressionEvaluates(): void
    {
        [$xpath, $context] = $this->ratesFixture();
        $compiler = $this->compiler();

        $true = $compiler->compile("some \$r in ram:Rate/xs:decimal(.) satisfies (\$r = 19)", '$context');
        $false = $compiler->compile("some \$r in ram:Rate/xs:decimal(.) satisfies (\$r = 5)", '$context');

        $this->assertTrue(eval('return ' . $true . ';'));
        $this->assertFalse(eval('return ' . $false . ';'));
    }

    public function testForExpressionReturnsSequence(): void
    {
        [$xpath, $context] = $this->ratesFixture();
        $php = $this->compiler()->compile("for \$r in ram:Rate/xs:decimal(.) return (\$r * 2)", '$context');

        $result = eval('return ' . $php . ';');

        $this->assertIsArray($result);
        $this->assertEquals([14.0, 38.0], array_map('floatval', $result));
    }

    public function testForExpressionWithMultipleBindingsReturnsCartesianSequence(): void
    {
        [$xpath, $context] = $this->ratesFixture();
        $php = $this->compiler()->compile(
            "for \$a in ram:Rate/xs:decimal(.), \$b in ram:Rate/xs:decimal(.) return (\$a + \$b)",
            '$context'
        );

        $result = eval('return ' . $php . ';');

        $this->assertEquals([14.0, 26.0, 26.0, 38.0], array_map('floatval', $result));
    }

    public function testForExpressionAllowsLaterBindingToReferenceEarlierVariable(): void
    {
        [$xpath, $context] = $this->ratesFixture();
        $php = $this->compiler()->compile(
            "for \$a in ram:Rate/xs:decimal(.), \$b in ram:Rate[xs:decimal(.) > \$a]/xs:decimal(.) return (\$a + \$b)",
            '$context'
        );

        $result = eval('return ' . $php . ';');

        $this->assertEquals([26.0], array_map('floatval', $result));
    }

    public function testEveryExpressionWithMultipleBindingsEvaluatesEveryCombination(): void
    {
        [$xpath, $context] = $this->ratesFixture();
        $compiler = $this->compiler();

        $true = $compiler->compile(
            "every \$a in ram:Rate/xs:decimal(.), \$b in ram:Rate/xs:decimal(.) satisfies (\$a >= 7 and \$b >= 7)",
            '$context'
        );
        $false = $compiler->compile(
            "every \$a in ram:Rate/xs:decimal(.), \$b in ram:Rate/xs:decimal(.) satisfies (\$a < \$b)",
            '$context'
        );

        $this->assertTrue(eval('return ' . $true . ';'));
        $this->assertFalse(eval('return ' . $false . ';'));
    }

    public function testUnsupportedQuantifierKeywordIsNotCompiledAsPath(): void
    {
        $this->expectException(RuntimeException::class);
        $this->compiler()->compile('every', '$context');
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

    /**
     * @return array{DOMXPath, \DOMNode}
     */
    private function vatFixture(string $category, string $rate, string $basisAmount): array
    {
        $xml = <<<XML
        <rsm:CrossIndustryInvoice xmlns:rsm="urn:rsm" xmlns:ram="urn:ram">
          <rsm:SupplyChainTradeTransaction>
            <ram:ApplicableHeaderTradeSettlement>
              <ram:ApplicableTradeTax>
                <ram:CategoryCode>{$category}</ram:CategoryCode>
                <ram:RateApplicablePercent>{$rate}</ram:RateApplicablePercent>
                <ram:BasisAmount>{$basisAmount}</ram:BasisAmount>
              </ram:ApplicableTradeTax>
            </ram:ApplicableHeaderTradeSettlement>
          </rsm:SupplyChainTradeTransaction>
        </rsm:CrossIndustryInvoice>
        XML;

        $document = new DOMDocument();
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rsm', 'urn:rsm');
        $xpath->registerNamespace('ram', 'urn:ram');

        return [$xpath, $xpath->query('//ram:ApplicableTradeTax')->item(0)];
    }

    /**
     * @return array{DOMXPath, \DOMNode}
     */
    private function ratesFixture(): array
    {
        $xml = '<root xmlns:ram="urn:ram"><ram:Rate>7</ram:Rate><ram:Rate>19</ram:Rate></root>';
        $document = new DOMDocument();
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:ram');

        return [$xpath, $document->documentElement];
    }
}
