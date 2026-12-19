<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;
use RuntimeException;

/**
 * Runs `tools/check-mutation-escapes.php` against summaries written to a temporary file,
 * so the mutation gate cannot be weakened without a failing test.
 *
 * The script is a gate, not package code, so these tests cover nothing.
 */
#[CoversNothing]
final class CheckMutationEscapesTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        $this->log = \tempnam(\sys_get_temp_dir(), 'infection-summary-') ?: throw new RuntimeException('No temp file.');
    }

    protected function tearDown(): void
    {
        if (\is_file($this->log)) {
            \unlink($this->log);
        }
    }

    #[Test]
    public function aRunWithNothingEscapedOrUncoveredPasses(): void
    {
        $this->write('{"stats":{"totalMutantsCount":4087,"escapedCount":0,"notCoveredCount":0}}');

        [$exit, $output] = $this->check();

        self::assertSame(0, $exit);
        self::assertSame("mutation-gate: 4087 mutants, 0 escaped, 0 uncovered.\n", $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failures(): iterable
    {
        yield 'two escaped, which Infection rounds to 100%' => [
            '{"stats":{"totalMutantsCount":4087,"escapedCount":2,"notCoveredCount":0}}',
            '2 escaped and 0 uncovered of 4087 mutants.',
        ];
        yield 'one uncovered' => [
            '{"stats":{"totalMutantsCount":4087,"escapedCount":0,"notCoveredCount":1}}',
            '0 escaped and 1 uncovered of 4087 mutants.',
        ];
        yield 'no mutants generated' => [
            '{"stats":{"totalMutantsCount":0,"escapedCount":0,"notCoveredCount":0}}',
            'Infection generated no mutants, so nothing was tested.',
        ];
        yield 'malformed JSON' => ['nope', 'the summary log is not valid JSON'];
        yield 'missing stats' => ['{}', 'has no integer `stats.totalMutantsCount`'];
        yield 'missing escaped count' => [
            '{"stats":{"totalMutantsCount":4087,"notCoveredCount":0}}',
            'has no integer `stats.escapedCount`',
        ];
        yield 'missing uncovered count' => [
            '{"stats":{"totalMutantsCount":4087,"escapedCount":0}}',
            'has no integer `stats.notCoveredCount`',
        ];
        yield 'a count that is not an integer' => [
            '{"stats":{"totalMutantsCount":4087,"escapedCount":"0","notCoveredCount":0}}',
            'has no integer `stats.escapedCount`',
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function aSummaryThatIsNotACleanRunFails(string $summary, string $expected): void
    {
        $this->write($summary);

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit);
        self::assertStringContainsString($expected, $output);
    }

    #[Test]
    public function aMissingLogFails(): void
    {
        \unlink($this->log);

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit);
        self::assertStringContainsString('so Infection did not finish', $output);
    }

    private function write(string $summary): void
    {
        \file_put_contents($this->log, $summary);
    }

    /**
     * @return array{int, string} the exit code, and stdout and stderr together
     */
    private function check(): array
    {
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/../../tools/check-mutation-escapes.php', $this->log],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not run the checker.');
        }

        // Older PHPStan releases type the pipes as mixed, so name what proc_open() promises.
        $streams = Type\dict(Type\int(), Type\resource())->coerce($pipes);
        $stdout = Type\resource()->coerce($streams[1] ?? null);
        $stderr = Type\resource()->coerce($streams[2] ?? null);
        $output = \stream_get_contents($stdout) . \stream_get_contents($stderr);
        \fclose($stdout);
        \fclose($stderr);

        return [\proc_close($process), $output];
    }
}
