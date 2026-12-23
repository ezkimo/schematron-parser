<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use DOMDocument;
use DOMNode;
use DOMXPath;
use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\ExpressionNormalizer;
use MMNewmedia\Schematron\Compiler\FunctionLoader;
use MMNewmedia\Schematron\Compiler\Functions\BooleanFunction;
use MMNewmedia\Schematron\Compiler\Functions\ConcatFunction;
use MMNewmedia\Schematron\Compiler\Functions\NotFunction;
use MMNewmedia\Schematron\Compiler\Functions\UpperCaseFunction;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Compiler\XPathValue;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A location path in a boolean context is true when its node-set is non-empty,
 * independent of the node's string value. PHP's truthiness of "0" and "" must
 * not leak into compiled XPath expressions.
 */
class CompileBooleanContextTest extends TestCase
{
    public function testBooleanValueUsesXPathSemantics(): void
    {
        $document = new DOMDocument();
        $document->loadXML('<root><zero>0</zero><empty></empty><value>19</value></root>');
        $xpath = new DOMXPath($document);

        $this->assertTrue(XPathValue::booleanValue($xpath->query('/root/zero')));
        $this->assertTrue(XPathValue::booleanValue($xpath->query('/root/empty')));
        $this->assertTrue(XPathValue::booleanValue($xpath->query('/root/value')));
        $this->assertFalse(XPathValue::booleanValue($xpath->query('/root/missing')));
        $this->assertTrue(XPathValue::booleanValue('0'));
        $this->assertFalse(XPathValue::booleanValue(''));
        $this->assertFalse(XPathValue::booleanValue(null));
        $this->assertFalse(XPathValue::booleanValue(0));
        $this->assertTrue(XPathValue::booleanValue(['x']));
        $this->assertFalse(XPathValue::booleanValue([false]));
        $this->assertFalse(XPathValue::booleanValue(['']));
        $this->assertTrue(XPathValue::booleanValue(['0']));
        $this->assertTrue(XPathValue::booleanValue($xpath->query('/root/zero')->item(0)));
    }

    public function testBarePathInOrCompilesWithBooleanValue(): void
    {
        $php = $this->compiler([UpperCaseFunction::class])->compile(
            $this->parser()->parse("(.[upper-case(ram:TypeCode) = 'VAT']/ram:RateApplicablePercent) or (.[upper-case(ram:TypeCode) = 'VAT']/ram:CategoryCode = 'O')"),
            '$context',
        );

        $this->assertStringContainsString('XPathValue::booleanValue(', $php);
        $this->assertStringContainsString('XPathValue::generalComparison(', $php);
    }

    public function testBarePathInAndCompilesWithBooleanValue(): void
    {
        $php = $this->compiler()->compile(
            $this->parser()->parse('ram:RateApplicablePercent and ram:CategoryCode'),
            '$context',
        );

        $this->assertSame(2, substr_count($php, 'XPathValue::booleanValue('));
        $this->assertStringNotContainsString('XPathValue::stringValue(', $php);
    }

    public function testNotAndBooleanFunctionsReceiveNodeSets(): void
    {
        $compiler = $this->compiler([NotFunction::class, BooleanFunction::class]);
        $parser = $this->parser();

        $notPhp = $compiler->compile($parser->parse('not(ram:RateApplicablePercent)'), '$context');
        $booleanPhp = $compiler->compile($parser->parse('boolean(ram:RateApplicablePercent)'), '$context');

        $this->assertStringContainsString('XPathValue::booleanValue', $notPhp);
        $this->assertStringNotContainsString('string(ram:RateApplicablePercent)', $notPhp);
        $this->assertStringContainsString('XPathValue::booleanValue', $booleanPhp);
        $this->assertStringNotContainsString('string(ram:RateApplicablePercent)', $booleanPhp);
    }

    #[DataProvider('rateValueProvider')]
    public function testRateApplicablePercentExistsIndependentlyOfItsValue(string $rateValue, bool $valid): void
    {
        [$xpath, $context] = $this->vatBreakdownFixture($rateValue);
        $expression = "(.[upper-case(ram:TypeCode) = 'VAT']/ram:RateApplicablePercent)"
            . " or (.[upper-case(ram:TypeCode) = 'VAT']/ram:CategoryCode = 'O')";

        $php = $this->fullCompiler()->compile($expression, '$context');
        $result = eval('return ' . $php . ';');

        $this->assertSame($valid, $result);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function rateValueProvider(): array
    {
        return [
            'zero' => ['0', true],
            'zero with decimals' => ['0.00', true],
            'empty element' => ['', true],
            'nineteen' => ['19', true],
        ];
    }

    public function testOrIsFalseWhenNeitherBranchMatches(): void
    {
        [$xpath, $context] = $this->vatBreakdownFixture('19', 'VAT', 'S', false);
        $expression = "(.[upper-case(ram:TypeCode) = 'VAT']/ram:RateApplicablePercent)"
            . " or (.[upper-case(ram:TypeCode) = 'VAT']/ram:CategoryCode = 'O')";

        $php = $this->fullCompiler()->compile($expression, '$context');

        $this->assertFalse(eval('return ' . $php . ';'));
    }

    public function testNotAndBooleanFunctionsEvaluateExistingZeroNodeCorrectly(): void
    {
        [$xpath, $context] = $this->vatBreakdownFixture('0');
        $compiler = $this->fullCompiler();

        $this->assertTrue(eval('return ' . $compiler->compile('boolean(ram:RateApplicablePercent)', '$context') . ';'));
        $this->assertFalse(eval('return ' . $compiler->compile('not(ram:RateApplicablePercent)', '$context') . ';'));
        $this->assertFalse(eval('return ' . $compiler->compile('boolean(ram:Missing)', '$context') . ';'));
        $this->assertTrue(eval('return ' . $compiler->compile('not(ram:Missing)', '$context') . ';'));
    }

    public function testStringContextsStillUseStringValue(): void
    {
        $php = $this->compiler([ConcatFunction::class])->compile(
            $this->parser()->parse("concat(ram:RateApplicablePercent, '!') = '0!'"),
            '$context',
        );

        $this->assertStringContainsString('string(ram:RateApplicablePercent)', $php);
    }

    private function parser(): XPathAstParser
    {
        return new XPathAstParser(new XPathTokenizer());
    }

    /** @param class-string[] $functions */
    private function compiler(array $functions = []): XPathAstCompiler
    {
        return new XPathAstCompiler($functions);
    }

    private function fullCompiler(): ExpressionCompiler
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__) . '/../src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();

        return new ExpressionCompiler(
            $this->parser(),
            $this->compiler($functions),
            new ExpressionNormalizer(),
        );
    }

    /**
     * @return array{DOMXPath, DOMNode}
     */
    private function vatBreakdownFixture(
        string $rateValue,
        string $typeCode = 'VAT',
        string $categoryCode = 'S',
        bool $withRate = true,
    ): array {
        $rate = $withRate ? '<ram:RateApplicablePercent>' . $rateValue . '</ram:RateApplicablePercent>' : '';
        $xml = '<ram:ApplicableTradeTax xmlns:ram="urn:test">'
            . '<ram:TypeCode>' . $typeCode . '</ram:TypeCode>'
            . '<ram:CategoryCode>' . $categoryCode . '</ram:CategoryCode>'
            . $rate
            . '</ram:ApplicableTradeTax>';

        $document = new DOMDocument();
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:test');

        return [$xpath, $xpath->query('/ram:ApplicableTradeTax')->item(0)];
    }
}
