<?php

declare(strict_types=1);

namespace MMNewmedia\Schematron;

use DOMDocument;
use DOMElement;
use DOMXPath;
use MMNewmedia\Schematron\Ast\AbstractNode;
use MMNewmedia\Schematron\Compiler\ExpressionCompiler;
use MMNewmedia\Schematron\Compiler\RuleNameShortener;
use MMNewmedia\Schematron\Compiler\RulePrettyPrinter;
use MMNewmedia\Schematron\Compiler\XPathAstCompiler;
use MMNewmedia\Schematron\Compiler\XPathVariableName;
use PhpParser\Error;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\UseItem;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use RuntimeException;
use Throwable;

final class SchematronCompilerService
{
    /** @var array<string, string> */
    private array $globalVariableBindings = [];

    /** @var list<string> */
    private array $userFunctionInitializers = [];

    public function __construct(
        protected readonly ExpressionCompiler $compiler,
        protected readonly string $outputDirectory,
    ) {}

    public function compile(string $schematronFile, string $namespace): void
    {
        clearstatcache();
        if (is_dir($this->outputDirectory) === false) {
            if (@mkdir($this->outputDirectory, 0777, true) === false) {
                throw new RuntimeException(sprintf(
                    'Failed to create output directory: %s',
                    $this->outputDirectory
                ));
            }
        }

        $dom = new DOMDocument();
        if (!$dom->load($schematronFile)) {
            throw new RuntimeException(sprintf('Failed to load Schematron file: %s', $schematronFile));
        }
        $this->expandIncludes($dom, $schematronFile);

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('sch', 'http://purl.oclc.org/dsdl/schematron');
        $xpath->registerNamespace('xsl', 'http://www.w3.org/1999/XSL/Transform');

        $this->compiler->clearUserFunctions();
        $globalLets = $this->globalLets($xpath);
        $this->globalVariableBindings = [];
        foreach ($globalLets as $letNode) {
            $name = $letNode->getAttribute('name');
            $this->globalVariableBindings[$name] = '$__schemaGlobals->get(' . var_export($name, true) . ')';
        }
        $this->userFunctionInitializers = $this->registerUserFunctions($xpath, $globalLets);
        $globalVariableInitializers = $this->compileLets($globalLets, true);

        $i = 0;
        $previousContexts = [];
        foreach ($xpath->query('//sch:rule') as $rule) {
            /** @var DOMElement $rule */
            $context = html_entity_decode($rule->getAttribute('context'), ENT_QUOTES | ENT_XML1);
            $contextPhp = null;

            try {
                $contextPhp = $this->compiler->compileContext($context, '$context');
            } catch (RuntimeException $exception) {
                throw new RuntimeException(sprintf(
                    'Failed to compile Schematron rule context "%s"',
                    $context,
                ), previous: $exception);
            }
            $pattern = $rule->parentNode;
            if ($pattern instanceof DOMElement && $pattern->localName === 'pattern') {
                $patternPath = $pattern->getNodePath();
                $earlierContexts = $previousContexts[$patternPath] ?? [];
                $previousContexts[$patternPath][] = $contextPhp;
                if ($earlierContexts !== []) {
                    $contextPhp = '\MMNewmedia\Schematron\Compiler\XPathValue::excludeNodes('
                        . $contextPhp . ', [' . implode(', ', $earlierContexts) . '])';
                }
            }

            $scopedVariableInitializers = $this->compileLets($this->applicableLets($rule, $xpath));

            foreach ($xpath->query('sch:assert | sch:report', $rule) as $testNode) {
                /** @var DOMElement $testNode */
                $test = html_entity_decode($testNode->getAttribute('test'), ENT_QUOTES | ENT_XML1);
                $message = trim($testNode->textContent);

                $compiled = $this->compiler->compileBoolean($test, '$context');
                $className = $this->normalizeClassName($testNode->getAttribute('id') ?: 'Rule-' . $i);

                $this->generateRuleClass(
                    $namespace,
                    $className,
                    $compiled,
                    $message,
                    $contextPhp,
                    $globalVariableInitializers,
                    $scopedVariableInitializers,
                    $this->userFunctionInitializers,
                );
                $i++;
            }
        }
    }

    /**
     * @return list<DOMElement>
     */
    private function applicableLets(DOMElement $rule, DOMXPath $xpath): array
    {
        $lets = [];
        $pattern = $rule->parentNode;

        if ($pattern instanceof DOMElement && $pattern->localName === 'pattern' && $pattern->getAttribute('id') !== 'variable-pattern') {
            foreach ($xpath->query('sch:let', $pattern) as $letNode) {
                if ($letNode instanceof DOMElement) {
                    $lets[] = $letNode;
                }
            }
        }

        foreach ($xpath->query('sch:let', $rule) as $letNode) {
            if ($letNode instanceof DOMElement) {
                $lets[] = $letNode;
            }
        }

        return $lets;
    }

    /**
     * @return list<DOMElement>
     */
    private function globalLets(DOMXPath $xpath): array
    {
        $lets = [];
        foreach ($xpath->query('/sch:schema/sch:let | /sch:schema/sch:pattern[@id="variable-pattern"]/sch:let') as $letNode) {
            if ($letNode instanceof DOMElement) {
                $lets[] = $letNode;
            }
        }

        return $lets;
    }

    private function compileLets(array $lets, bool $global = false): array
    {
        $initializers = [];
        foreach ($lets as $letNode) {
            $name = $letNode->getAttribute('name');
            $value = html_entity_decode($letNode->getAttribute('value'), ENT_QUOTES | ENT_XML1);

            try {
                $initializers[$name] = $global
                    ? $this->compiler->compileExpressionWithVariableBindings($value, '$__schemaContext', $this->globalVariableBindings)
                    : $this->compiler->compileValue($value, '$context');
            } catch (Throwable $exception) {
                throw new RuntimeException(sprintf(
                    'Failed to compile Schematron let "%s" with value "%s"',
                    $name,
                    $value,
                ), previous: $exception);
            }
        }

        return $initializers;
    }

    private function expandIncludes(DOMDocument $document, string $sourceFile, array $includeChain = []): void
    {
        $sourcePath = realpath($sourceFile) ?: $sourceFile;
        if (in_array($sourcePath, $includeChain, true)) {
            throw new RuntimeException(sprintf('Circular Schematron include: %s', $sourcePath));
        }
        $includeChain[] = $sourcePath;

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('sch', 'http://purl.oclc.org/dsdl/schematron');
        foreach ($xpath->query('//sch:include') as $include) {
            if (!$include instanceof DOMElement) {
                continue;
            }

            $includedFile = realpath(dirname($sourcePath) . '/' . $include->getAttribute('href'));
            if ($includedFile === false) {
                throw new RuntimeException(sprintf(
                    'Schematron include not found: %s',
                    $include->getAttribute('href'),
                ));
            }

            $includedDocument = new DOMDocument();
            if (!$includedDocument->load($includedFile)) {
                throw new RuntimeException(sprintf('Failed to load Schematron include: %s', $includedFile));
            }
            $this->expandIncludes($includedDocument, $includedFile, $includeChain);

            $replacement = $document->importNode($includedDocument->documentElement, true);
            $include->parentNode?->replaceChild($replacement, $include);
        }
    }

    private function registerUserFunctions(DOMXPath $xpath, array $globalLets): array
    {
        $functions = [];
        foreach ($xpath->query('//xsl:function') as $functionNode) {
            if ($functionNode instanceof DOMElement) {
                $functions[] = $functionNode;
            }
        }

        foreach ($functions as $functionNode) {
            $name = $functionNode->getAttribute('name');
            $this->compiler->registerUserFunction(
                $name,
                static function (array $arguments, string $context, XPathAstCompiler $astCompiler) use ($name): string {
                    $argumentExpressions = array_map(
                        static fn(AbstractNode $argument): string => $astCompiler->compileWithVariableBindings(
                            $argument,
                            $context,
                            [],
                        ),
                        $arguments,
                    );

                    return '$__xslFunctions->call('
                        . var_export($name, true)
                        . ', [' . implode(', ', $argumentExpressions) . '])';
                },
            );
            if ($functionNode->getAttribute('as') === 'xs:decimal') {
                $this->compiler->registerDecimalUserFunction(
                    $name,
                    static function (array $arguments, string $context, XPathAstCompiler $astCompiler) use ($name): string {
                        $argumentExpressions = array_map(
                            static fn(AbstractNode $argument): string => $astCompiler->compileWithVariableBindings(
                                $argument,
                                $context,
                                [],
                            ),
                            $arguments,
                        );

                        return '$__xslFunctions->call('
                            . var_export($name . '#decimal', true)
                            . ', [' . implode(', ', $argumentExpressions) . '])';
                    },
                );
            }
        }

        $globalVariableNames = ['$__schemaGlobals'];
        $initializers = [
            '$__xslFunctions = new \\MMNewmedia\\Schematron\\Compiler\\XsltFunctionRegistry();',
        ];

        foreach ($functions as $functionNode) {
            $name = $functionNode->getAttribute('name');
            $parameters = [];
            foreach ($xpath->query('xsl:param', $functionNode) as $parameterNode) {
                if ($parameterNode instanceof DOMElement) {
                    $parameters[] = $parameterNode->getAttribute('name');
                }
            }

            $bindings = $this->globalVariableBindings;
            $parameterAssignments = [];
            foreach ($parameters as $index => $parameter) {
                $parameterVariable = XPathVariableName::toPhp($parameter);
                $bindings[$parameter] = $parameterVariable;
                $parameterAssignments[] = $parameterVariable . ' = $__xslArguments[' . $index . '];';
            }

            $captures = array_merge(['$__xslFunctions', '$xpath', '$context'], $globalVariableNames);
            $captures = array_values(array_unique($captures));
            $variants = $functionNode->getAttribute('as') === 'xs:decimal' ? [false, true] : [false];
            foreach ($variants as $decimal) {
                [$statements, $result] = $this->compileXsltBlock($functionNode, '$context', $bindings, $decimal);
                $body = [
                    '$__xslArguments = func_get_args();',
                    sprintf(
                        'if (count($__xslArguments) !== %d) { throw new \\RuntimeException(sprintf(%s, count($__xslArguments))); }',
                        count($parameters),
                        var_export(sprintf('Function %s expects %d arguments, received %%d', $name, count($parameters)), true),
                    ),
                    ...$parameterAssignments,
                    ...$statements,
                    'return (' . $result . ');',
                ];

                $initializers[] = '$__xslFunctions->register('
                    . var_export($name . ($decimal ? '#decimal' : ''), true)
                    . ', static function () use (' . implode(', ', $captures) . ") {\n    "
                    . implode("\n    ", $body)
                    . "\n});";
            }
        }

        return $initializers;
    }

    /** @return array{0: list<string>, 1: string} */
    private function compileXsltBlock(DOMElement $parent, string $context, array $bindings, bool $decimal = false): array
    {
        $statements = [];

        foreach ($parent->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->namespaceURI !== 'http://www.w3.org/1999/XSL/Transform') {
                continue;
            }

            if ($child->localName === 'param') {
                continue;
            }

            if ($child->localName === 'variable') {
                $name = $child->getAttribute('name');
                $phpName = '$__xsl_' . trim(XPathVariableName::toPhp($name), '$');
                if ($child->hasAttribute('select')) {
                    $value = $this->compiler->compileExpressionWithVariableBindings(
                        $child->getAttribute('select'),
                        $context,
                        $bindings,
                    );
                } else {
                    $value = var_export(trim($child->textContent), true);
                }
                $statements[] = $phpName . ' = (' . $value . ');';
                $bindings[$name] = $phpName;
                continue;
            }

            if ($child->localName === 'sequence') {
                $expression = $child->getAttribute('select');
                return [$statements, $decimal
                    ? $this->compiler->compileDecimalExpressionWithVariableBindings($expression, $context, $bindings)
                    : $this->compiler->compileExpressionWithVariableBindings($expression, $context, $bindings)];
            }

            if ($child->localName === 'choose') {
                $branches = [];
                $otherwise = "''";
                foreach ($child->childNodes as $branch) {
                    if (!$branch instanceof DOMElement || $branch->namespaceURI !== 'http://www.w3.org/1999/XSL/Transform') {
                        continue;
                    }

                    [$branchStatements, $branchResult] = $this->compileXsltBlock($branch, $context, $bindings, $decimal);
                    $branchExpression = $this->compileXsltClosure($branchStatements, $branchResult, $bindings);
                    if ($branch->localName === 'otherwise') {
                        $otherwise = $branchExpression;
                    } elseif ($branch->localName === 'when') {
                        $test = $this->compiler->compileExpressionWithVariableBindings(
                            'boolean(' . $branch->getAttribute('test') . ')',
                            $context,
                            $bindings,
                        );
                        $branches[] = [$test, $branchExpression];
                    }
                }

                foreach (array_reverse($branches) as [$test, $branchExpression]) {
                    $otherwise = '((' . $test . ') ? (' . $branchExpression . ') : (' . $otherwise . '))';
                }

                return [$statements, $otherwise];
            }

            throw new RuntimeException(sprintf('Unsupported XSLT function instruction: %s', $child->localName));
        }

        throw new RuntimeException(sprintf(
            'XSLT function %s has no supported result instruction',
            $parent->getAttribute('name') ?: $parent->localName,
        ));
    }

    private function compileXsltClosure(array $statements, string $result, array $bindings): string
    {
        $captures = ['$xpath', '$context', '$__xslFunctions'];
        foreach ($bindings as $binding) {
            preg_match_all('/\$[A-Za-z_][A-Za-z0-9_]*/', $binding, $matches);
            array_push($captures, ...$matches[0]);
        }
        $captures = array_values(array_unique($captures));
        return '(function() use (' . implode(', ', $captures) . ") {\n"
            . '    ' . implode("\n    ", $statements) . "\n"
            . '    return (' . $result . ");\n})()";
    }

    protected function generateRuleClass(
        string $namespace,
        string $className,
        string $phpExpression,
        string $message,
        ?string $contextPhp,
        array $globalVariableInitializers = [],
        array $scopedVariableInitializers = [],
        array $userFunctionInitializers = [],
    ): void
    {
        $message = addslashes($message);

        $globalVariableCode = '';
        foreach ($globalVariableInitializers as $name => $expression) {
            $globalVariableCode .= '        $__schemaGlobals->register(' . var_export($name, true)
                . ', static function () use ($xpath, $__schemaContext, $__schemaGlobals, $__xslFunctions) { return ('
                . $expression . "); });\n";
        }
        foreach ($globalVariableInitializers as $name => $_) {
            $globalVariableCode .= '        ' . XPathVariableName::toPhp($name) . ' = '
                . $this->globalVariableBindings[$name] . ";\n";
        }
        $scopedVariableCode = $this->renderVariableInitializers($scopedVariableInitializers);
        $userFunctionCode = implode("\n        ", $userFunctionInitializers);

        $contextMethod = '';
        if ($contextPhp !== null) {
            $contextMethod = <<<PHP

    /** @return iterable<DOMNode> */
    public static function context(DOMXPath \$xpath, DOMNode \$context): iterable
    {
        \$__schemaContext = \$context instanceof \DOMDocument ? \$context : \$context->ownerDocument;
        \$__schemaGlobals = new \MMNewmedia\Schematron\Compiler\XPathGlobalVariables();
        {$userFunctionCode}
{$globalVariableCode}
{$scopedVariableCode}        return ({$contextPhp});
    }

PHP;
        }

        $code = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use DOMNode;
use DOMXPath;

final class {$className}
{
    public static function validate(DOMXPath \$xpath, DOMNode \$context): bool
    {
        \$__schemaContext = \$context instanceof \DOMDocument ? \$context : \$context->ownerDocument;
        \$__schemaGlobals = new \MMNewmedia\Schematron\Compiler\XPathGlobalVariables();
        {$userFunctionCode}
{$globalVariableCode}
{$scopedVariableCode}        return ({$phpExpression});
    }

    public static function message(): string
    {
        return "{$message}";
    }
{$contextMethod}}
PHP;

        try {
            $statements = (new ParserFactory())->createForHostVersion()->parse($code);
        } catch (Error $exception) {
            throw new RuntimeException(sprintf('Failed to generate rule class: %s', $className), previous: $exception);
        }
        if ($statements === null) {
            throw new RuntimeException(sprintf('Failed to generate rule class: %s', $className));
        }

        $shortener = new RuleNameShortener();
        $traverser = new NodeTraverser($shortener);
        $statements = $traverser->traverse($statements);
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $imports = [];
                foreach ($shortener->usedNames() as $name => $_) {
                    $imports[] = new Stmt\Use_([new UseItem(new Name($name))]);
                }
                array_splice($statement->stmts, 0, 0, $imports);
            }
        }
        $code = (new RulePrettyPrinter())->prettyPrintFile($statements) . "\n";

        if (file_put_contents($this->outputDirectory . '/' . $className . '.php', $code) === false) {
            throw new RuntimeException(sprintf(
                'Failed to write rule class: %s',
                $this->outputDirectory . '/' . $className . '.php'
            ));
        }
    }

    private function renderVariableInitializers(array $initializers): string
    {
        $code = '';
        foreach ($initializers as $name => $expression) {
            $code .= '        ' . XPathVariableName::toPhp($name) . " = ({$expression});\n";
        }

        return $code;
    }

    protected function normalizeClassName(string $message): string
    {
        $normalized = preg_replace_callback('/-(.?)/', function($matches) {
            return ucfirst($matches[1]);
        }, $message) ?? $message;
        $normalized = preg_replace('/[^A-Za-z0-9_]/', '', $normalized) ?? '';

        if ($normalized === '' || preg_match('/^[A-Za-z_]/', $normalized) !== 1) {
            $normalized = '_' . $normalized;
        }

        return $normalized . 'Rule';
    }
}