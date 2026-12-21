<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Ast\XPathTokenizer;
use MMNewmedia\Schematron\Compiler\CodedbCodeList;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\ExpressionNormalizer;
use MMNewmedia\Schematron\Compiler\FunctionLoader;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Parser\XPathAstParser;
use Override;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The boolean-context compiler must apply the document() codedb special case,
 * just like the normal compiler. Otherwise codedb membership checks used as
 * operands of and/or/not()/boolean() throw while compiling the rule set.
 */
final class CompileBooleanDocumentCodeListTest extends TestCase
{
    private ?string $codedbDirectory = null;

    #[Override]
    protected function tearDown(): void
    {
        $this->resetCodedbState();

        if ($this->codedbDirectory !== null) {
            $file = $this->codedbDirectory . '/test_codedb.xml';
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir($this->codedbDirectory)) {
                rmdir($this->codedbDirectory);
            }

            $this->codedbDirectory = null;
        }
    }

    public function testCodedbMembershipAsRightOperandOfOrCompilesToCodeListLookup(): void
    {
        $php = $this->compile(
            "string-length(\$codeValue3)=0 or document('FACTUR-X_MINIMUM_codedb.xml')/codedb/cl[@id=3]/enumeration[@value=\$codeValue3]"
        );

        $this->assertStringContainsString("CodedbCodeList::has('FACTUR-X_MINIMUM_codedb.xml', 3,", $php);
        $this->assertStringContainsString(' || ', $php);
        $this->assertStringNotContainsString('document(', $php);
    }

    public function testCodedbMembershipAsLeftOperandOfAndCompilesToCodeListLookup(): void
    {
        $php = $this->compile(
            "document('FACTUR-X_MINIMUM_codedb.xml')/codedb/cl[@id=3]/enumeration[@value=\$codeValue3] and string-length(\$codeValue3) > 0"
        );

        $this->assertStringContainsString("CodedbCodeList::has('FACTUR-X_MINIMUM_codedb.xml', 3,", $php);
        $this->assertStringContainsString(' && ', $php);
        $this->assertStringNotContainsString('document(', $php);
    }

    public function testCodedbMembershipInNotAndBooleanFunctionsCompiles(): void
    {
        $path = "document('FACTUR-X_MINIMUM_codedb.xml')/codedb/cl[@id=3]/enumeration[@value=\$codeValue3]";

        $notPhp = $this->compile('not(' . $path . ')');
        $booleanPhp = $this->compile('boolean(' . $path . ')');

        foreach ([$notPhp, $booleanPhp] as $php) {
            $this->assertStringContainsString("CodedbCodeList::has('FACTUR-X_MINIMUM_codedb.xml', 3,", $php);
            $this->assertStringNotContainsString('document(', $php);
        }
    }

    public function testCodedbMembershipIsEvaluatedInBooleanContext(): void
    {
        $this->writeCodedbFixture();

        $php = $this->compile(
            "document('test_codedb.xml')/codedb/cl[@id=3]/enumeration[@value=\$codeValue3] and string-length(\$codeValue3) > 0"
        );

        $this->assertTrue($this->evaluate($php, 'S'));
        $this->assertTrue($this->evaluate($php, 'O'));
        $this->assertFalse($this->evaluate($php, 'X'));
    }

    private function compile(string $expression): string
    {
        $functions = (new FunctionLoader(
            dirname(__DIR__) . '/../src/Schematron/Compiler/Functions',
            'MMNewmedia\\Schematron\\Compiler\\Functions',
        ))->load();

        $compiler = new ExpressionCompiler(
            new XPathAstParser(new XPathTokenizer()),
            new XPathAstCompiler($functions),
            new ExpressionNormalizer(),
        );

        return $compiler->compile($expression, '$context');
    }

    private function evaluate(string $php, string $codeValue3): bool
    {
        return (bool) eval('return ' . $php . ';');
    }

    private function writeCodedbFixture(): void
    {
        $directory = sys_get_temp_dir() . '/schematron-parser-codedb-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        $this->codedbDirectory = $directory;

        file_put_contents($directory . '/test_codedb.xml', <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <codedb>
            <cl id="3">
                <enumeration value="S" />
                <enumeration value="O" />
            </cl>
        </codedb>
        XML);

        CodedbCodeList::setBaseDirectories([$directory]);
    }

    /**
     * Restores the lazy default state of CodedbCodeList after tests that
     * override its base directories with a temporary fixture.
     */
    private function resetCodedbState(): void
    {
        $reflection = new ReflectionClass(CodedbCodeList::class);

        foreach (['documents', 'xpaths', 'indexes', 'resolvedPaths'] as $property) {
            $reflection->getProperty($property)->setValue(null, []);
        }

        $reflection->getProperty('baseDirectories')->setValue(null, null);
    }
}
