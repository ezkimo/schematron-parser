<?php

declare(strict_types=1);

namespace MMNewmedia\Tests\Compiler;

use MMNewmedia\Schematron\Compiler\XsltFunctionRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class XsltFunctionRegistryTest extends TestCase
{
    public function testRegisteredFunctionCanCallItselfRecursively(): void
    {
        $functions = new XsltFunctionRegistry();
        $functions->register('test:countdown', static function (int $value) use ($functions): int {
            return $value === 0 ? 0 : $functions->call('test:countdown', [$value - 1]) + 1;
        });

        $this->assertSame(8, $functions->call('test:countdown', [8]));
    }

    public function testUnknownFunctionFailsClearly(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown XSLT function: test:missing');

        (new XsltFunctionRegistry())->call('test:missing', []);
    }
}