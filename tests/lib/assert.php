<?php
/**
 * Minimal test registry and assertions. No framework.
 *
 * A test file calls bn_test('name', fn () => ...). The runner sets the suite
 * (unit/static/db) before including the file, then runs the registered tests.
 * Assertions use strict comparison: money is compared as exact strings or
 * integers, never as floats.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

final class BnAssertFail extends Exception
{
}

final class BnSkip extends Exception
{
}

$GLOBALS['__bn_tests'] = [];
$GLOBALS['__bn_suite'] = '';

function bn_test(string $name, callable $fn): void
{
    $GLOBALS['__bn_tests'][] = ['suite' => $GLOBALS['__bn_suite'], 'name' => $name, 'fn' => $fn];
}

function bn_export($value): string
{
    return var_export($value, true);
}

function bn_assert_same($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new BnAssertFail($label . ': expected ' . bn_export($expected) . ', got ' . bn_export($actual));
    }
}

function bn_assert_true(bool $condition, string $label): void
{
    if (!$condition) {
        throw new BnAssertFail($label . ': expected true');
    }
}

/**
 * Assert that $fn throws an instance of $class.
 */
function bn_assert_throws(string $class, callable $fn, string $label): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new BnAssertFail($label . ': expected ' . $class . ', got ' . get_class($e) . ' (' . $e->getMessage() . ')');
    }
    throw new BnAssertFail($label . ': expected ' . $class . ', nothing was thrown');
}

/**
 * Mark the current test as a known gap: reported as SKIP(reason), never PASS.
 */
function bn_skip(string $reason): void
{
    throw new BnSkip($reason);
}

/**
 * Run every registered test of $suite. Returns [passed, failed, skipped].
 */
function bn_run_suite(string $suite): array
{
    $passed = 0;
    $failed = 0;
    $skipped = 0;

    foreach ($GLOBALS['__bn_tests'] as $t) {
        if ($t['suite'] !== $suite) {
            continue;
        }
        try {
            ($t['fn'])();
            $passed++;
            echo "  PASS {$t['name']}\n";
        } catch (BnSkip $e) {
            $skipped++;
            echo "  SKIP({$e->getMessage()}) {$t['name']}\n";
        } catch (BnAssertFail $e) {
            $failed++;
            echo "  FAIL {$t['name']}: {$e->getMessage()}\n";
        } catch (Throwable $e) {
            $failed++;
            echo "  FAIL {$t['name']}: " . get_class($e) . ': ' . $e->getMessage()
                . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }

    return [$passed, $failed, $skipped];
}
