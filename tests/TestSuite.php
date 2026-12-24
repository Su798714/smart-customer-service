<?php
/** 极简测试运行器，无外部依赖，便于在课堂/离线环境执行。 */
declare(strict_types=1);

final class TestSuite
{
    private int $passed = 0;
    /** @var array<int, array{name:string,error:string}> */
    private array $failures = [];
    private float $startedAt;

    public function __construct()
    {
        $this->startedAt = microtime(true);
        echo "=== Smart Customer Service · 自动化回归测试 ===\n";
    }

    public function run(string $name, callable $test): void
    {
        try {
            $test($this);
            $this->passed++;
            echo "[PASS] {$name}\n";
        } catch (Throwable $e) {
            $location = basename($e->getFile()) . ':' . $e->getLine();
            foreach ($e->getTrace() as $frame) {
                if (isset($frame['file']) && basename($frame['file']) !== 'TestSuite.php') {
                    $location .= ' ← ' . basename($frame['file']) . ':' . ($frame['line'] ?? '?');
                    break;
                }
            }
            $this->failures[] = ['name' => $name, 'error' => get_class($e) . ' @ ' . $location . ': ' . $e->getMessage()];
            echo "[FAIL] {$name}\n       {$location} {$e->getMessage()}\n";
        }
    }

    public function assertTrue(bool $actual, string $message = ''): void
    {
        if ($actual !== true) {
            throw new RuntimeException($message !== '' ? $message : '期望 true，实际 false');
        }
    }

    public function assertFalse(bool $actual, string $message = ''): void
    {
        if ($actual !== false) {
            throw new RuntimeException($message !== '' ? $message : '期望 false，实际 true');
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(
                ($message !== '' ? $message . '；' : '') . '期望 ' . json_encode($expected, JSON_UNESCAPED_UNICODE)
                . '，实际 ' . json_encode($actual, JSON_UNESCAPED_UNICODE)
            );
        }
    }

    public function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException(($message !== '' ? $message . '；' : '') . '未找到文本：' . $needle);
        }
    }

    public function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException(($message !== '' ? $message . '；' : '') . '不应出现文本：' . $needle);
        }
    }

    public function assertThrows(string $expectedClass, callable $callback, string $messagePart = ''): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if (!$e instanceof $expectedClass) {
                throw new RuntimeException("期望抛出 {$expectedClass}，实际 " . get_class($e) . '：' . $e->getMessage());
            }
            if ($messagePart !== '' && !str_contains($e->getMessage(), $messagePart)) {
                throw new RuntimeException("异常消息未包含「{$messagePart}」：" . $e->getMessage());
            }
            return;
        }
        throw new RuntimeException("期望抛出 {$expectedClass}，但未抛出异常");
    }

    public function summary(): int
    {
        $elapsed = number_format(microtime(true) - $this->startedAt, 2);
        echo str_repeat('-', 52) . "\n";
        echo "通过 {$this->passed} 项，失败 " . count($this->failures) . " 项，用时 {$elapsed}s\n";
        if ($this->failures) {
            echo "失败详情：\n";
            foreach ($this->failures as $failure) {
                echo " - {$failure['name']}: {$failure['error']}\n";
            }
            return 1;
        }
        return 0;
    }
}
