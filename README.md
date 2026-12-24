# Componenta VarExport

Componenta VarExport turns supported PHP values into deterministic, executable PHP expressions. It is designed for generated configuration and dependency-injection files: the library returns an expression only and never writes files or adds a PHP tag, `return`, or a terminating semicolon.

Requires PHP 8.4 or later.

## Installation

```bash
composer require componenta/var-export:^3.1
```

## Quick start

```php
use Componenta\VarExport\VarExport;

$exporter = VarExport::withDefaults();

$expression = $exporter->export([
    'debug' => false,
    'ports' => [80, 443],
]);
```

The result is ready to embed in generated PHP:

```php
[
    "debug" => false,
    "ports" => [
        80,
        443,
    ],
]
```

## Public API

```php
namespace Componenta\VarExport;

interface VarExportInterface
{
    public function export(mixed $var): ?string;
}

interface VarExportAwareInterface
{
    public function withVarExport(VarExport $varExport): static;
}

final class VarExport
{
    public function __construct(VarExportInterface ...$exporters);
    public static function withDefaults(?bool $targetStrictTypes = null): self;
    public function export(mixed $var): string;
}
```

`VarExport` asks exporters in constructor order for the root value and for every nested array value. An exporter returns `null` when it does not support a value; every string, including an empty string, completes the chain. Custom exporters are responsible for returning a valid standalone PHP expression.

If you generate a file with `declare(strict_types=1)`, use `VarExport::withDefaults(targetStrictTypes: true)`. Pass `false` for a file with weak typing. A mismatch raises `ExportException` during export, including for closures inside nested arrays. Capturing a closure as a value remains unsupported. The exception context includes `source_strict_types` and `target_strict_types`. With the default `null`, the target mode is unknown until loading. The generated expression always checks the actual mode when loaded. For a custom chain, pass the same option to `new ClosureExporter(targetStrictTypes: true)`.

`withDefaults()` installs these public exporters in order:

1. `ScalarExporter`
2. `ArrayExporter`
3. `EnumExporter`
4. `ClosureExporter`

## Supported values

- `null`, booleans, integers, floats, and strings;
- `INF`, `-INF`, `NAN`, signed zero, control characters, and binary string bytes;
- enum cases as fully qualified `\ClassName::Case` expressions;
- ordered arrays using four-space indentation and trailing commas;
- source-backed portable closures with safe scalar, enum, and array captures inlined into the expression.

Default exporters reject arbitrary objects and resources. Arrays whose next append index or internal pointer cannot be reproduced by a PHP array literal also raise `ExportException`; this applies to nested arrays and closure captures. A nonempty array must point to its first element: moving its pointer with `next()`, `end()`, or `prev()` can make it nonportable. Validation leaves the original pointer unchanged. This is a literal-level guarantee, not a serialization of Zend's internal hash-table allocation or mutation history: pointer behavior after later mutations can differ even when the current pointer and next numeric index match. For example, removing a numeric key can leave an array that looks identical to a literal but behaves differently on the next `[]` append, including after inserting a negative integer key. The default recursive traversal, including direct use of a bound `ArrayExporter`, rejects arrays nested deeper than 256 levels and rejects array references. Captured values retain their separate 64-level traversal limit. Config and DI integrations can add their own exporters before the defaults:

```php
use Componenta\VarExport\ArrayExporter;
use Componenta\VarExport\ClosureExporter;
use Componenta\VarExport\EnumExporter;
use Componenta\VarExport\ScalarExporter;
use Componenta\VarExport\VarExport;

$exporter = new VarExport(
    new ConfigValueExporter(),
    new ScalarExporter(),
    new ArrayExporter(),
    new EnumExporter(),
    new ClosureExporter(),
);
```

Composite exporters implement both `VarExportInterface` and `VarExportAwareInterface`. Their `withVarExport()` method must return a bound copy. The orchestrator replaces the original exporter with that copy, so exporter instances remain reusable. `withVarExport()` is a binding operation only: attempting to export before the orchestrator finishes binding raises `ExportException`. The `Internal` namespace and methods marked `@internal` are not supported extension contracts.

`ArrayExporter` and `ClosureExporter` are composite exporters. When used directly, bind them first:

```php
$arrayExporter = (new ArrayExporter())
    ->withVarExport(VarExport::withDefaults());

$expression = $arrayExporter->export(['answer' => 42]);
```

## Closure portability

`ClosureExporter` reads the closure's source, verifies the reflected source location, resolves portable global functions and constants, freezes safe captures, and prints a canonical expression.

Referenced classes, interfaces, traits and enums are not bundled into the generated expression. Other than the closure's own class scope, their availability is not checked during export or restoration; PHP resolves them as needed. The target environment must provide compatible dependencies, including declarations that exist only in the provider source file.

PHP automatic globals (`$GLOBALS`, `$_SERVER`, `$_ENV`, and the other superglobals) remain runtime lookups. They are not treated as captures and are not frozen into the generated expression.

The generated closure preserves its original named class scope or absence of class scope, irrespective of the loading class. A named scope must be available as a user-defined class, interface or trait in the loading environment; an unavailable or incompatible scope raises `ExportException`. The generated expression records whether the provider source uses `strict_types`. Loading it from a file compiled under the opposite mode throws `ExportException` instead of silently changing closure behavior. Generated closure expressions isolate tick declarations from the surrounding generated file. A nonzero external tick setting in the provider is rejected, including semicolon declarations in earlier namespaces or functions; an effective reset to zero is supported.

It rejects behavior that cannot be reproduced safely in a generated file, including:

- captures by reference and references inside captured arrays;
- capture values deeper than 64 traversal levels;
- `$this`, anonymous or incompatible class scope, and static local state;
- captured objects, resources, and closures;
- named callables;
- `eval`, include/require, PHP mode switches, nonportable external `declare` directives, magic constants and direct references to the file-specific `__COMPILER_HALT_OFFSET__` (including `constant()` and `defined()` lookups with literal names, concatenations, simple statically resolvable conditionals, array offsets, or names identifiable from captures and unpacked arguments), nested named declarations, unresolved unqualified namespace-fallback symbols and ambiguous unqualified function calls with both a global and a namespaced target, runtime user constants, and functions defined only in the provider source file;
- missing, structurally changed, ambiguous, or invalid source.

The same portability check applies to a direct constant reference and to a known name passed to `constant()` or `defined()`. It rejects both `__COMPILER_HALT_OFFSET__` and user constants defined at export time, including those created with `define()`.

The check follows string byte offsets (including negative indexes), interpolation, concatenation of scalars and `null`, and simple conditions using negation, strict scalar comparisons and short-circuit AND/OR. It follows captured array elements and argument spreads, including empty spreads. A local array reference can supply a known initial value. An unrelated reference or unknown value does not prevent checking another known element. A dynamic key or spread can still make the selection uncertain. For `??` the check follows the fallback on a missing array element, a missing string byte, or an offset on a known null, boolean, integer or float.

The check also follows unary `+` and `-` on known numeric values, including numeric strings. A reference to a missing array element starts as `null`. In a read-only arrow function, a variable missing from the reflected captures can select the fallback of `??`. Parameters and superglobals remain dynamic. In weakly typed source files the check accounts for scalar arguments converted to string, including unpacked arguments.

A matching initial capture can cause rejection even if later reassigned. Names obtained only at runtime (including indirect callable invocations) are not statically verified and must not refer to file-dependent constants.

Unqualified function and constant names with namespace fallback are resolved at export time and emitted as fully qualified names. Load the provider's relevant dependencies before exporting. If a namespaced function is declared after export but before the original closure first calls it, PHP may select a different function than the restored closure. Matching behavior requires stable name resolution in the source and target environments.

The provider source must not be modified after the runtime closure is created. Capture order is compared for explicit capture lists and for arrow expressions with verified Zend traversal order (including arrays, binary operators, conditionals, unary operators, casts, array access, calls, interpolation and nested closure captures). Other expressions use conservative capture-set matching. PHP Reflection does not expose closure body opcodes, so a body-only edit that preserves the reflected location, signature, and captures cannot be detected safely without executing user code.

On PHP 8.6 a parameter of a nested arrow function shadows the corresponding outer variable during capture discovery. On PHP 8.4 and 8.5 the same read can add a capture to the enclosing arrow. Export follows the running engine. When two expressions on the same line have indistinguishable metadata, put them on separate lines.

When PHP-Parser's literal decoder (including heredoc/nowdoc delimiters and indentation) fails because of a restrictive PCRE backtrack or recursion limit, export retries parsing with a bounded standard limit for that setting only. The previous setting is restored on success or failure. Ordinary syntax errors and unrelated failures are not retried; if parsing still fails, the library rejects the expression. Simple string interpolation offsets are decoded without PCRE, preserving Zend's distinction between integer and string offsets (including the negative integer boundary). Native warnings during parsing are converted to exceptions and the caller's error handler is restored. Custom exporters run outside the retry.

## Trust boundary

VarExport generates executable PHP, not sandboxed code. Export only trusted source-backed closures and use trusted custom exporters. The portability analysis preserves behavior; it does not restrict what a restored closure may do when invoked. Captured values may contain secrets that become part of the generated expression. Protect generated artifacts against unauthorized reads and writes, and do not evaluate untrusted generated code.

## Errors

All library exceptions implement `Componenta\VarExport\Exception\ExceptionInterface`. The `VarExportInterface::export()` contract uses this interface: return `null` for unsupported values, and throw an exception implementing `ExceptionInterface` when a recognized value cannot be exported safely. Custom exporters may use their own exception classes implementing the interface.

- `ExportException` means an exporter recognized the value but could not produce a safe expression.
- `UnsupportedValueException` means every exporter returned `null`.

Exceptions thrown by custom exporters are not intercepted.

## Development

```bash
composer validate --strict
composer cs-check
composer phpstan
composer test
composer test-coverage
composer mutation
composer benchmark
```

The supported test matrix is PHP 8.4 and PHP 8.5.

The mutation command and full-suite replay use the same fixed random-order seed (314159) for reproducibility; ordinary test runs retain randomized order. Pest selects tests using line coverage, so a lazily initialized cache may be covered only by the first test that initializes it. To independently recheck surviving, uncovered and timed-out mutations with the entire test suite, generate an inventory and replay it in the same checkout and dependency installation:

```bash
COMPONENTA_MUTATION_MANIFEST=/tmp/var-export-mutations.json composer mutation
composer mutation:recheck -- /tmp/var-export-mutations.json
```

The inventory fingerprints project source, tests, tools, Composer lock and installed dependency files, PHPUnit configuration, and the PHP version, extensions and INI files. Generated vendor caches and mutation files are excluded. Changed inputs invalidate the inventory; regenerate it before replaying. Symlinked dependency directories are not supported by this fingerprint check. The fingerprint does not include arbitrary effective INI overrides or environment variables. Run both Composer commands using the same CLI PHP configuration and environment. The replay starts fresh PHP processes using PHP_BINARY; parent-only command-line switches such as `php -d`, `-n` and `-c` are not inherited. Configure shared settings through the CLI INI files or the same `PHPRC` and `PHP_INI_SCAN_DIR`, rather than supplying parent-only switches.

Run the second command even if Pest reports a score below 90%. It verifies the unmutated suite first, then runs an identical-byte replacement control for each source file using the actual mutation instrumentation. A failed identity control aborts the replay without publishing a score. Additional detections require a test failure or error recorded in JUnit; the report retains the failing test identities. It retains every mutation in the denominator and never counts timeouts as detections. The original Pest threshold remains unchanged; the supplemental rechecked score is reported separately. CI runs both checks. PHP subprocess tests inherit the active mutation through a test-only bootstrap, so they exercise the same source replacement as the main Pest process rather than silently loading the original implementation.

The benchmark reports median microseconds per operation over five samples for scalars, arrays, enums, closure export with a fresh and reused exporter, and loading generated closure expressions. Run it on the same PHP version and machine when comparing revisions; do not compare absolute timings across environments.
