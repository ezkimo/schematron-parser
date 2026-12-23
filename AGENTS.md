# Repository guidance

## Project

- This is a PHP library that compiles Schematron and XPath expressions into PHP
  rule classes. Keep compilation and generated rules usable without Java or Saxon.
- `src/Schematron/Ast/` and `Parser/` tokenize and parse expressions;
  `Compiler/` compiles them; `SchematronCompilerService.php` generates rule
  classes. Tests mirror these areas under `tests/`.
- Use the PHP versions, extensions, and Composer dependencies declared in
  `composer.json`. Do not modify `vendor/` directly.

## Changes and verification

- Preserve existing public APIs and XPath/Schematron semantics, including
  variable scope, node sequences, rule context, and decimal precision.
- Add focused regression tests for changed behavior, including execution of
  generated rules when relevant. Report unsupported constructs explicitly.
- Run the relevant PHPUnit tests with `composer test` or
  `vendor/bin/phpunit <test-file>`. Run `composer psalm` for static analysis.
- Saxon may be used externally as an optional reference for comparison, but
  must not become a build, test-suite, or runtime dependency.
