<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Schematron;

use DirectoryIterator;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\ExpressionNormalizer;
use MMNewmedia\Schematron\Compiler\FunctionLoader;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use MMNewmedia\Schematron\SchematronCompilerService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Die Generierung der Regel-Klassen schreibt eine Datei pro Regel in das
 * Ausgabe-Verzeichnis. Das Verzeichnis wird einmalig angelegt und die
 * generierten Dateien werden überschrieben, wenn sie bereits existieren.
 */
class SchematronCompilerServiceTest extends TestCase
{
    private const SCHEMATRON_FILE = __DIR__ . '/../data/schematron/rules.sch';

    /** @var array<string> */
    private array $temporaryDirectories = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            if (is_dir($directory)) {
                self::deleteDirectory($directory);
            } elseif (is_file($directory)) {
                unlink($directory);
            }
        }

        $this->temporaryDirectories = [];
    }

    public function testCreatesOutputDirectoryWhenMissing(): void
    {
        $outputDirectory = $this->outputDirectory('creates-directory');

        $this->assertFalse(is_dir($outputDirectory));

        $this->schematronCompilerService($outputDirectory)->compile(self::SCHEMATRON_FILE, 'MyProject');

        $this->assertTrue(is_dir($outputDirectory));
    }

    public function testGeneratedRuleClassContainsExpectedCode(): void
    {
        $outputDirectory = $this->outputDirectory('generated-code');

        $this->schematronCompilerService($outputDirectory)->compile(self::SCHEMATRON_FILE, 'MyProject');

        $content = file_get_contents($outputDirectory . '/Rule0Rule.php');

        $this->assertNotFalse($content);
        $this->assertStringContainsString('final class Rule0Rule', $content);
        $this->assertStringContainsString('$nodeCount', $content);
        $this->assertStringContainsString('At least one node', $content);
        $this->assertStringContainsString('public static function context', $content);
    }

    public function testGeneratedRulesAreReadableAndExecutable(): void
    {
        $outputDirectory = $this->outputDirectory('readable-rules');
        $this->schematronCompilerService($outputDirectory)->compile(
            __DIR__ . '/../data/schematron/readable-rules.sch',
            'ReadableRulesTest',
        );

        $root = dirname(__DIR__, 2);
        foreach ([
            [$root . '/vendor/bin/phpcs', '--standard=PSR12', $outputDirectory],
            [$root . '/vendor/bin/psalm', '--config=' . $root . '/psalm.xml', '--no-cache', '--no-progress', $outputDirectory],
        ] as $arguments) {
            $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, ...$arguments]));
            $output = [];
            exec($command . ' 2>&1', $output, $status);
            $this->assertSame(0, $status, implode("\n", $output));
        }

        $document = new \DOMDocument();
        $document->loadXML('<root><item>3.0</item><item>other</item></root>');
        $xpath = new \DOMXPath($document);

        foreach (['SIMPLE', 'SCOPED', 'QUANTIFIED', 'DECIMAL', 'CAPTURES', 'LITERAL', 'BOOLEAN', 'PRECEDENCE', 'FALSE', 'NODES', 'NORMALIZE', 'NORMALIZECONTEXT'] as $name) {
            require_once $outputDirectory . '/' . $name . 'Rule.php';
            $rule = new \ReflectionClass('ReadableRulesTest\\' . $name . 'Rule');
            $contexts = $rule->getMethod('context')->invoke(null, $xpath, $document);
            $this->assertCount(in_array($name, ['NODES', 'NORMALIZECONTEXT'], true) ? 2 : 1, $contexts, $name);
            foreach ($contexts as $context) {
                $this->assertSame($name !== 'FALSE', $rule->getMethod('validate')->invoke(null, $xpath, $context), $name);
            }
        }
    }

    public function testCompilesIncludedGlobalLetsAndSchemaDefinedFunctions(): void
    {
        $sourceDirectory = $this->temporaryDirectory('global-lets-and-functions');
        mkdir($sourceDirectory, 0777, true);

        file_put_contents($sourceDirectory . '/common.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<pattern xmlns="http://purl.oclc.org/dsdl/schematron" id="variable-pattern">
    <let name="expected-value" value="'Xok'"/>
    <let name="prefix-value" value="'X'"/>
    <let name="a-b" value="'dash'"/>
    <let name="a_b" value="'underscore'"/>
    <let name="context" value="'context-value'"/>
    <let name="xpath" value="'xpath-value'"/>
    <let name="doc-value" value="root/value"/>
    <let name="computed" value="u:prefix('global')"/>
    <let name="forward" value="$later"/>
    <let name="later" value="'later'"/>
</pattern>
XML);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:test:functions"
        xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <include href="common.sch"/>
    <xsl:function name="u:prefix">
        <xsl:param name="value"/>
        <xsl:sequence select="concat($prefix-value, $value)"/>
    </xsl:function>
    <xsl:function name="u:countdown">
        <xsl:param name="value"/>
        <xsl:sequence select="if ($value = 0) then u:prefix('ok') else u:countdown($value - 1)"/>
    </xsl:function>
    <xsl:function name="u:chooseStatus">
        <xsl:param name="value"/>
        <xsl:choose>
            <xsl:when test="$value = 0">
                <xsl:sequence select="u:prefix('ok')"/>
            </xsl:when>
            <xsl:otherwise>
                <xsl:sequence select="'other'"/>
            </xsl:otherwise>
        </xsl:choose>
    </xsl:function>
    <xsl:function name="u:code">
        <xsl:param name="value"/>
        <xsl:variable name="selected" select="$value/@code"/>
        <xsl:sequence select="$selected"/>
    </xsl:function>
    <pattern id="custom">
        <let name="prefix-value" value="'Y'"/>
        <rule context="root/item">
            <let name="prefix-value" value="'Z'"/>
            <assert id="CUSTOM" test="u:countdown(4) = $expected-value">Custom function rule</assert>
            <assert id="CHOOSE" test="u:chooseStatus(0) = $expected-value">Choose function rule</assert>
            <assert id="SCOPE" test="$prefix-value = 'Z'">Rule-level variable shadows pattern and global values</assert>
            <assert id="NAMES" test="$a-b = 'dash' and $a_b = 'underscore' and $context = 'context-value' and $xpath = 'xpath-value'">Distinct variable names</assert>
            <assert id="FUNCTION-NODES" test="u:code(.) = 'EA'">Function node argument and return value</assert>
            <assert id="GLOBAL-CONTEXT" test="$doc-value = 'document' and $computed = 'Xglobal' and $forward = 'later'">Global context and function</assert>
        </rule>
    </pattern>
</schema>
XML);

        $outputDirectory = $this->outputDirectory('global-lets-and-functions');
        $this->schematronCompilerService($outputDirectory)->compile($sourceDirectory . '/rules.sch', 'MyProject');
        require_once $outputDirectory . '/CUSTOMRule.php';
        require_once $outputDirectory . '/CHOOSERule.php';
        require_once $outputDirectory . '/SCOPERule.php';
        require_once $outputDirectory . '/NAMESRule.php';
        require_once $outputDirectory . '/FUNCTIONNODESRule.php';
        require_once $outputDirectory . '/GLOBALCONTEXTRule.php';

        $document = new \DOMDocument();
        $document->loadXML('<root><value>document</value><item code="EA">ok</item></root>');
        $xpath = new \DOMXPath($document);
        $context = $xpath->query('/root/item')->item(0);

        $rule = new \ReflectionClass('MyProject\\CUSTOMRule');
        $this->assertTrue($rule->getMethod('validate')->invoke(null, $xpath, $context));
        $chooseRule = new \ReflectionClass('MyProject\\CHOOSERule');
        $this->assertTrue($chooseRule->getMethod('validate')->invoke(null, $xpath, $context));
        $scopedRule = new \ReflectionClass('MyProject\\SCOPERule');
        $this->assertTrue($scopedRule->getMethod('validate')->invoke(null, $xpath, $context));
        $namesRule = new \ReflectionClass('MyProject\\NAMESRule');
        $this->assertTrue($namesRule->getMethod('validate')->invoke(null, $xpath, $context));
        $nodeRule = new \ReflectionClass('MyProject\\FUNCTIONNODESRule');
        $this->assertTrue($nodeRule->getMethod('validate')->invoke(null, $xpath, $context));
        $globalRule = new \ReflectionClass('MyProject\\GLOBALCONTEXTRule');
        $this->assertTrue($globalRule->getMethod('validate')->invoke(null, $xpath, $context));
    }

    public function testDecimalComparisonWithSchemaDefinedFunction(): void
    {
        $sourceDirectory = $this->temporaryDirectory('decimal-function');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:test" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <xsl:function name="u:decimalOrZero" as="xs:decimal">
        <xsl:param name="element"/>
        <xsl:sequence select="if (boolean($element)) then xs:decimal($element) else 0"/>
    </xsl:function>
    <pattern><rule context="price">
        <assert id="PRICE" test="xs:decimal(net) = xs:decimal(gross) - u:decimalOrZero(allowance)">Price</assert>
    </rule></pattern>
</schema>
XML);
        $outputDirectory = $this->outputDirectory('decimal-function');
        $this->schematronCompilerService($outputDirectory)->compile($sourceDirectory . '/rules.sch', 'DecimalFunctionTest');
        require_once $outputDirectory . '/PRICERule.php';
        $rule = new \ReflectionClass('DecimalFunctionTest\\PRICERule');

        foreach ([
            ['2.48', '2.75', '<allowance>0.275</allowance>', false],
            ['2.475', '2.75', '<allowance>0.275</allowance>', true],
            ['2.75', '2.75', '', true],
            ['1.00000000000000000001', '2', '<allowance>0.99999999999999999999</allowance>', true],
            ['1', '2', '<allowance>0.99999999999999999999</allowance>', false],
        ] as [$net, $gross, $allowance, $expected]) {
            $document = new \DOMDocument();
            $document->loadXML("<price><net>{$net}</net><gross>{$gross}</gross>{$allowance}</price>");
            $xpath = new \DOMXPath($document);
            $this->assertSame($expected, $rule->getMethod('validate')->invoke(null, $xpath, $document->documentElement));
        }
    }

    public function testDecimalVariablesRetainPrecision(): void
    {
        $sourceDirectory = $this->temporaryDirectory('decimal-variables');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:test" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <let name="amount" value="xs:decimal('0.30000000000000000001')"/>
    <let name="zero" value="xs:decimal('0')"/>
    <xsl:function name="u:identity" as="xs:decimal">
        <xsl:param name="value"/>
        <xsl:sequence select="$value"/>
    </xsl:function>
    <pattern><rule context="root">
        <assert id="ADD" test="xs:decimal('0.1') + xs:decimal('0.20000000000000000001') = $amount">Addition</assert>
        <assert id="DISTINCT" test="$amount != xs:decimal('0.3')">Precision</assert>
        <assert id="FUNCTION" test="u:identity($amount) = xs:decimal('0.30000000000000000001')">Function</assert>
        <assert id="ZERO" test="not($zero)">Boolean</assert>
        <assert id="SEQUENCE" test="$amount = (xs:decimal('0.3'), xs:decimal('0.30000000000000000001'))">Sequence</assert>
    </rule></pattern>
</schema>
XML);
        $outputDirectory = $this->outputDirectory('decimal-variables');
        $this->schematronCompilerService($outputDirectory)->compile($sourceDirectory . '/rules.sch', 'DecimalVariableTest');
        $document = new \DOMDocument();
        $document->loadXML('<root/>');
        $xpath = new \DOMXPath($document);

        foreach (['ADD', 'DISTINCT', 'FUNCTION', 'ZERO', 'SEQUENCE'] as $name) {
            require_once $outputDirectory . '/' . $name . 'Rule.php';
            $rule = new \ReflectionClass('DecimalVariableTest\\' . $name . 'Rule');
            $this->assertTrue($rule->getMethod('validate')->invoke(null, $xpath, $document->documentElement), $name);
        }
    }

    public function testOnlyFirstMatchingRuleInEachPatternIsApplied(): void
    {
        $sourceDirectory = $this->temporaryDirectory('overlapping-rules');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron">
    <pattern>
        <rule context="item[@special]"><assert id="FIRST" test="true()">First rule</assert></rule>
        <rule context="item"><assert id="SECOND" test="true()">Second rule</assert></rule>
    </pattern>
    <pattern>
        <rule context="item"><assert id="OTHER" test="true()">Other pattern</assert></rule>
    </pattern>
</schema>
XML);
        $outputDirectory = $this->outputDirectory('overlapping-rules');
        $this->schematronCompilerService($outputDirectory)->compile($sourceDirectory . '/rules.sch', 'OverlapTest');
        $document = new \DOMDocument();
        $document->loadXML('<root><item id="a" special="yes"/><item id="b"/></root>');
        $xpath = new \DOMXPath($document);

        foreach (['FIRST' => ['a'], 'SECOND' => ['b'], 'OTHER' => ['a', 'b']] as $name => $expected) {
            require_once $outputDirectory . '/' . $name . 'Rule.php';
            $rule = new \ReflectionClass('OverlapTest\\' . $name . 'Rule');
            $contexts = $rule->getMethod('context')->invoke(null, $xpath, $document);
            $ids = [];
            foreach ($contexts as $context) {
                $ids[] = $context->getAttribute('id');
            }
            $this->assertSame($expected, $ids, $name);
        }
    }

    public function testGeneratedRulesPreserveBooleanValuesAndVariablesInsideClosures(): void
    {
        $sourceDirectory = $this->temporaryDirectory('boolean-and-closure-scope');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:test" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <let name="version" value="'3.0'"/>
    <xsl:function name="u:check">
        <xsl:param name="value"/>
        <xsl:choose>
            <xsl:when test="$value = $version">
                <xsl:variable name="local" select="'ok'"/>
                <xsl:sequence select="$local"/>
            </xsl:when>
            <xsl:otherwise><xsl:sequence select="'wrong'"/></xsl:otherwise>
        </xsl:choose>
    </xsl:function>
    <pattern>
        <let name="is-present" value="exists(/root/item[text() = $version])"/>
        <let name="codes" value="('326', '380')"/>
        <rule context="/root">
            <let name="first-path" value="missing-first"/>
            <let name="second-path" value="missing-second"/>
            <assert id="PATH" test="address">Address exists</assert>
            <assert id="ZERO" test="'0'">Nonempty string</assert>
            <assert id="EMPTY" test="''">Empty string</assert>
            <assert id="VERSION" test="$is-present and u:check($version) = 'ok'">Scoped variables</assert>
            <assert id="QUANTIFIER" test="some $item in item satisfies $item = $version">Quantified variable</assert>
            <assert id="COUNT" test="count(item[text() = $version]) = 1">Variable inside count</assert>
            <assert id="EMPTY-NODES" test="not(exists(($first-path, $second-path)))">Empty node sequences</assert>
            <assert id="CODES" test="'380' = $codes">String sequence variable</assert>
            <assert id="FOR-FALSE" test="for $value in '' return false()">Atomic sequence boolean</assert>
            <assert id="FOR-TRUE" test="for $value in '' return true()">Empty string is an item</assert>
        </rule>
        <rule context="item | /root/other">
            <assert id="RELATIVE" test="true()">Relative match pattern</assert>
        </rule>
    </pattern>
    <pattern>
        <let name="is-present" value="exists(/root/item[text() = $version])"/>
        <rule context="(/root | /missing)[$is-present]">
            <assert id="UNION" test="true()">Absolute union predicate</assert>
        </rule>
    </pattern>
</schema>
XML);

        $outputDirectory = $this->outputDirectory('boolean-and-closure-scope');
        $this->schematronCompilerService($outputDirectory)->compile($sourceDirectory . '/rules.sch', 'BooleanScopeTest');
        foreach (['PATH', 'ZERO', 'EMPTY', 'VERSION', 'QUANTIFIER', 'COUNT', 'EMPTYNODES', 'CODES', 'FORFALSE', 'FORTRUE', 'RELATIVE', 'UNION'] as $name) {
            require_once $outputDirectory . '/' . $name . 'Rule.php';
        }

        $document = new \DOMDocument();
        $document->loadXML('<root><item>3.0</item><nested><item>other</item></nested><other/><address/></root>');
        $xpath = new \DOMXPath($document);
        $context = $document->documentElement;

        $version = new \ReflectionClass('BooleanScopeTest\\VERSIONRule');
        $path = new \ReflectionClass('BooleanScopeTest\\PATHRule');
        $zero = new \ReflectionClass('BooleanScopeTest\\ZERORule');
        $empty = new \ReflectionClass('BooleanScopeTest\\EMPTYRule');
        $quantifier = new \ReflectionClass('BooleanScopeTest\\QUANTIFIERRule');
        $count = new \ReflectionClass('BooleanScopeTest\\COUNTRule');
        $emptyNodes = new \ReflectionClass('BooleanScopeTest\\EMPTYNODESRule');
        $codes = new \ReflectionClass('BooleanScopeTest\\CODESRule');
        $forFalse = new \ReflectionClass('BooleanScopeTest\\FORFALSERule');
        $forTrue = new \ReflectionClass('BooleanScopeTest\\FORTRUERule');
        $relative = new \ReflectionClass('BooleanScopeTest\\RELATIVERule');
        $union = new \ReflectionClass('BooleanScopeTest\\UNIONRule');
        $this->assertCount(1, $version->getMethod('context')->invoke(null, $xpath, $document));
        $this->assertCount(3, $relative->getMethod('context')->invoke(null, $xpath, $document));
        $this->assertCount(3, $relative->getMethod('context')->invoke(null, $xpath, $context));
        $this->assertCount(1, $union->getMethod('context')->invoke(null, $xpath, $document));
        $this->assertTrue($path->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($zero->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertFalse($empty->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($version->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($quantifier->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($count->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($emptyNodes->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($codes->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertFalse($forFalse->getMethod('validate')->invoke(null, $xpath, $context));
        $this->assertTrue($forTrue->getMethod('validate')->invoke(null, $xpath, $context));
        $context->appendChild($document->createElement('missing-first'));
        $this->assertFalse($emptyNodes->getMethod('validate')->invoke(null, $xpath, $context));
        $context->removeChild($context->getElementsByTagName('address')->item(0));
        $this->assertFalse($path->getMethod('validate')->invoke(null, $xpath, $context));
    }

    public function testMissingIncludeFailsWithItsPath(): void
    {
        $sourceDirectory = $this->temporaryDirectory('missing-include');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<schema xmlns="http://purl.oclc.org/dsdl/schematron">
    <include href="missing.sch"/>
</schema>
XML);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schematron include not found: missing.sch');

        $this->schematronCompilerService($this->outputDirectory('missing-include'))
            ->compile($sourceDirectory . '/rules.sch', 'MyProject');
    }

    public function testCircularIncludesFailWithTheRepeatedFile(): void
    {
        $sourceDirectory = $this->temporaryDirectory('circular-includes');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/first.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<schema xmlns="http://purl.oclc.org/dsdl/schematron">
    <include href="second.sch"/>
</schema>
XML);
        file_put_contents($sourceDirectory . '/second.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<pattern xmlns="http://purl.oclc.org/dsdl/schematron">
    <include href="first.sch"/>
</pattern>
XML);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular Schematron include:');

        $this->schematronCompilerService($this->outputDirectory('circular-includes'))
            ->compile($sourceDirectory . '/first.sch', 'MyProject');
    }

    public function testUnsupportedXsltInstructionFailsClearly(): void
    {
        $sourceDirectory = $this->temporaryDirectory('unsupported-xslt-instruction');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:test:functions"
        xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <xsl:function name="u:test">
        <xsl:value-of select="'unsupported'"/>
    </xsl:function>
    <pattern id="custom">
        <rule context="root/item">
            <assert id="CUSTOM" test="u:test() = 'unsupported'">Custom function rule</assert>
        </rule>
    </pattern>
</schema>
XML);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported XSLT function instruction: value-of');

        $this->schematronCompilerService($this->outputDirectory('unsupported-xslt-instruction'))
            ->compile($sourceDirectory . '/rules.sch', 'MyProject');
    }

    public function testSchemaDefinedFunctionsDoNotLeakBetweenCompilations(): void
    {
        $sourceDirectory = $this->temporaryDirectory('function-scope');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/first.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron" xmlns:u="urn:test" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <xsl:function name="u:test"><xsl:sequence select="true()"/></xsl:function>
    <pattern><rule context="root"><assert id="FIRST" test="u:test()">First</assert></rule></pattern>
</schema>
XML);
        file_put_contents($sourceDirectory . '/second.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron" xmlns:u="urn:test">
    <pattern><rule context="root"><assert id="SECOND" test="u:test()">Second</assert></rule></pattern>
</schema>
XML);
        $service = $this->schematronCompilerService($this->outputDirectory('function-scope'));
        $service->compile($sourceDirectory . '/first.sch', 'FunctionScopeTest');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("No function handler for 'u:test'");
        $service->compile($sourceDirectory . '/second.sch', 'FunctionScopeTest');
    }

    public function testCircularGlobalVariablesFailClearly(): void
    {
        $sourceDirectory = $this->temporaryDirectory('circular-global-variables');
        mkdir($sourceDirectory, 0777, true);
        file_put_contents($sourceDirectory . '/rules.sch', <<<'XML'
<schema xmlns="http://purl.oclc.org/dsdl/schematron">
    <let name="first" value="$second"/>
    <let name="second" value="$first"/>
    <pattern><rule context="root"><assert id="CYCLE" test="$first">Cycle</assert></rule></pattern>
</schema>
XML);
        $output = $this->outputDirectory('circular-global-variables');
        $this->schematronCompilerService($output)->compile($sourceDirectory . '/rules.sch', 'CircularGlobalTest');
        require_once $output . '/CYCLERule.php';
        $document = new \DOMDocument();
        $document->loadXML('<root/>');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular global Schematron variable: first');
        $rule = new \ReflectionClass('CircularGlobalTest\\CYCLERule');
        $rule->getMethod('validate')->invoke(null, new \DOMXPath($document), $document->documentElement);
    }

    public function testExistingRuleClassFileIsOverwritten(): void
    {
        $outputDirectory = $this->outputDirectory('overwrite');
        mkdir($outputDirectory);
        file_put_contents($outputDirectory . '/Rule0Rule.php', 'STALE CONTENT');

        $this->schematronCompilerService($outputDirectory)->compile(self::SCHEMATRON_FILE, 'MyProject');

        $content = file_get_contents($outputDirectory . '/Rule0Rule.php');

        $this->assertStringContainsString('final class Rule0Rule', $content);
        $this->assertStringNotContainsString('STALE CONTENT', $content);
    }

    public function testOutputDirectoryCreationFailureThrowsRuntimeException(): void
    {
        // Eine Datei existiert bereits an der Stelle, an der das Verzeichnis angelegt werden soll
        $parentDirectory = $this->temporaryDirectory('invalid-directory');
        mkdir($parentDirectory, 0777, true);
        $outputDirectory = $parentDirectory . '/not-a-directory';
        file_put_contents($outputDirectory, 'not a directory');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create output directory: ' . $outputDirectory);

        $this->schematronCompilerService($outputDirectory)->compile(self::SCHEMATRON_FILE, 'MyProject');
    }

    public function testOutputDirectoryCreationFailsWhenParentIsFile(): void
    {
        $parentDirectory = $this->temporaryDirectory('invalid-parent');
        mkdir($parentDirectory, 0777, true);
        $parentFile = $parentDirectory . '/file';
        file_put_contents($parentFile, 'not a directory');
        $outputDirectory = $parentFile . '/child';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create output directory: ' . $outputDirectory);

        $this->schematronCompilerService($outputDirectory)->compile(self::SCHEMATRON_FILE, 'MyProject');
    }

    /**
     * Baut den SchematronCompilerService mit einem frischen ExpressionCompiler.
     */
    private function schematronCompilerService(string $outputDirectory): SchematronCompilerService
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__, 2) . '/src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();

        $expressionCompiler = new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler($functions),
            new ExpressionNormalizer(),
        );

        return new SchematronCompilerService($expressionCompiler, $outputDirectory);
    }

    /**
     * Erstellt den Namen eines temporären Ausgabe-Verzeichnisses.
     *
     * @return string
     */
    private function outputDirectory(string $identifier): string
    {
        $directory = sys_get_temp_dir() . '/schematron-compiler-service-' . $identifier . '-' . uniqid();

        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    /**
     * Erstellt den Namen einer temporären Eltern-Verzeichnis, die im Fehlerfall verwendet wird.
     *
     * @return string
     */
    private function temporaryDirectory(string $identifier): string
    {
        $directory = sys_get_temp_dir() . '/schematron-compiler-service-' . $identifier . '-' . uniqid();

        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    /**
     * Entfernt alle Dateien des angegebenen Verzeichnisses samt Unterverzeichnissen.
     *
     * @param string $directory
     */
    private static function deleteDirectory(string $directory): void
    {
        foreach (new DirectoryIterator($directory) as $file) {
            if ($file->isDot()) {
                continue;
            }

            $path = $file->getPathname();

            if ($file->isFile()) {
                unlink($path);
            } elseif ($file->isDir()) {
                self::deleteDirectory($path);
            }
        }

        rmdir($directory);
    }
}
