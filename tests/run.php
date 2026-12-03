<?php
declare(strict_types=1);

/*
 * Zero-dependency test runner.
 *   php tests/run.php            run everything
 *   php tests/run.php Parser     run test files whose name contains "Parser"
 */

putenv('DB_DRIVER=sqlite');
putenv('DB_PATH=:memory:');
putenv('CM_TESTING=1'); // app/Database.php then refuses the real storage/ database
putenv('LLM_BASE_URL=http://127.0.0.1:9/v1');
// Media tests write files: keep them out of the real storage/ folder.
$testStorage = sys_get_temp_dir() . '/chatmind-tests-' . getmypid();
@mkdir($testStorage, 0775, true);
putenv('CM_STORAGE_DIR=' . $testStorage);
register_shutdown_function(static function () use ($testStorage): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testStorage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($testStorage);
});
require dirname(__DIR__) . '/app/bootstrap.php';

final class T
{
    public static int $passed = 0;
    public static array $failures = [];
    public static string $current = '';

    public static function eq(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected === $actual) {
            self::$passed++;
            return;
        }
        self::$failures[] = sprintf("%s\n      %s\n      expected: %s\n      actual:   %s", self::$current, $msg, var_export($expected, true), var_export($actual, true));
    }

    public static function ok(bool $cond, string $msg = ''): void
    {
        self::eq(true, $cond, $msg);
    }

    public static function contains(string $needle, string $haystack, string $msg = ''): void
    {
        self::ok(str_contains($haystack, $needle), $msg ?: "expected to contain: {$needle}");
    }

    public static function throws(callable $fn, string $msg = ''): void
    {
        try {
            $fn();
            self::ok(false, $msg ?: 'expected an exception');
        } catch (Throwable) {
            self::$passed++;
        }
    }
}

/** Register a test. */
function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = [$name, $fn];
}

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    if ($filter === '' || str_contains(basename($file), $filter)) {
        require $file;
    }
}

$start = microtime(true);
foreach ($GLOBALS['__tests'] ?? [] as [$name, $fn]) {
    T::$current = $name;
    $before = count(T::$failures);
    try {
        $fn();
    } catch (Throwable $e) {
        T::$failures[] = "{$name}\n      threw " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    echo count(T::$failures) === $before ? "\033[32m  ✔\033[0m {$name}\n" : "\033[31m  ✘\033[0m {$name}\n";
}

$ms = round((microtime(true) - $start) * 1000);
echo "\n";
foreach (T::$failures as $f) {
    echo "\033[31m  FAIL\033[0m {$f}\n\n";
}
$total = count($GLOBALS['__tests'] ?? []);
echo sprintf("  %d tests, %d assertions, %d failures (%dms)\n", $total, T::$passed + count(T::$failures), count(T::$failures), $ms);
exit(T::$failures ? 1 : 0);
