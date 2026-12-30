<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Str;
use Psl\Type;
use RuntimeException;

/**
 * Runs `tools/run-mago-perimeter.php` against a small project whose `vendor/bin/mago`
 * is a script that answers as each test says, so the guard cannot be weakened
 * without a failing test.
 *
 * Mago itself is not run here: Composer downloads its binary on first use, and these
 * tests also run where nothing else needs it. The wrapper proves the real rules on
 * every `composer test:guard`, by planting a class that breaks them.
 */
#[CoversNothing]
final class RunMagoPerimeterTest extends TestCase
{
    private const string CLEAN = 'INFO No issues found.';

    private const string REFUSED = "error[must-be-final]: Structural flaw\nerror[must-implement]: Structural flaw";

    private const string CONFIG = <<<'TOML'
        [guard.perimeter]
        layering = [
            "JoelButcher\\Ledger\\Core",
            "JoelButcher\\Ledger\\Infra",
        ]

        [[guard.perimeter.rules]]
        namespace = "JoelButcher\\Ledger\\Core"
        permit = ["@native"]

        [[guard.perimeter.rules]]
        namespace = "JoelButcher\\Ledger\\Infra"
        permit = ["@native"]

        [[guard.structural.rules]]
        on = "JoelButcher\\Ledger\\Core\\Events\\**"
        target = "class"
        must-be-final = true
        must-implement = "Acme\\Payload"
        TOML;

    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/guarded-project-' . \uniqid(more_entropy: true);

        \mkdir("{$this->root}/vendor/bin", recursive: true);
        \mkdir("{$this->root}/src/Core/Events", recursive: true);
        \file_put_contents("{$this->root}/src/Core/Events/BookOpened.php", '<?php');
        $this->configure(self::CONFIG);
        $this->mago();
    }

    protected function tearDown(): void
    {
        foreach (['vendor/bin/mago', 'src/Core/Events/BookOpened.php', 'mago.toml', 'calls.log'] as $file) {
            if (!\is_file("{$this->root}/{$file}")) {
                continue;
            }

            \unlink("{$this->root}/{$file}");
        }

        foreach (['vendor/bin', 'vendor', 'src/Core/Events', 'src/Core', 'src', ''] as $directory) {
            \rmdir("{$this->root}/{$directory}");
        }
    }

    #[Test]
    public function aCleanRunOfBothKindsPasses(): void
    {
        [$exit, $output] = $this->guard();

        self::assertSame(0, $exit, $output);
        self::assertStringEndsWith(
            "guard-wrapper: perimeter evaluated across 2 namespaces, all ruled.\n"
            . "guard-wrapper: structural rules evaluated: 1, each refusing a planted violation.\n",
            $output,
        );
    }

    /**
     * A bare `mago guard` obeys `guard.mode`, which can switch either kind off without a word.
     */
    #[Test]
    public function eachKindIsAskedForByName(): void
    {
        $this->guard();

        $calls = Str\split(Str\trim((string) \file_get_contents("{$this->root}/calls.log")), "\n");

        self::assertCount(3, $calls);
        self::assertSame("--workspace {$this->root} guard --perimeter", $calls[0]);
        self::assertSame("--workspace {$this->root} guard --structural", $calls[1] ?? null);
        // Mago picks another format in a GitHub workflow, where the planted class must be recognised too.
        self::assertStringEndsWith(' guard --structural --reporting-format=medium', $calls[2] ?? '');
    }

    /**
     * @return iterable<string, array{array{int, string}, array{int, string}, array{int, string}, string}>
     */
    public static function runsThatMustFail(): iterable
    {
        $clean = [0, self::CLEAN];
        $refused = [1, self::REFUSED];

        yield 'a perimeter violation' => [[1, 'error: not permitted'], $clean, $refused, 'error: not permitted'];
        yield 'a structural violation' => [$clean, [1, 'error[must-be-final]'], $refused, 'error[must-be-final]'];
        yield 'a perimeter that was skipped' => [
            [0, "WARN Perimeter guard checks were skipped due to missing configuration.\n" . self::CLEAN],
            $clean,
            $refused,
            'mago reported skipped work for --perimeter',
        ];
        yield 'structural rules that were skipped' => [
            $clean,
            [0, "WARN Structural guard checks were skipped based on the current configuration.\n" . self::CLEAN],
            $refused,
            'mago reported skipped work for --structural',
        ];
        yield 'a perimeter run that found no files' => [
            [0, 'WARN No files found to check with guard.'],
            $clean,
            $refused,
            "mago exited 0 for --perimeter but did not report 'No issues found'",
        ];
        yield 'a structural run that found no files' => [
            $clean,
            [0, 'WARN No files found to check with guard.'],
            $refused,
            "mago exited 0 for --structural but did not report 'No issues found'",
        ];
        yield 'a planted class that no rule refuses' => [$clean, $clean, $clean, 'planted there for `must-be-final`'];
        yield 'a planted class that only one key refuses' => [
            $clean,
            $clean,
            [1, 'error[must-be-final]: Structural flaw'],
            'planted there for `must-implement`',
        ];
        yield 'a planted class that is reported and let through' => [
            $clean,
            $clean,
            [0, self::REFUSED],
            'planted there for `must-be-final`',
        ];
    }

    /**
     * @param array{int, string} $perimeter
     * @param array{int, string} $structural
     * @param array{int, string} $canary
     */
    #[Test]
    #[DataProvider('runsThatMustFail')]
    public function aRunThatProvesNothingOrFindsAViolationFails(
        array $perimeter,
        array $structural,
        array $canary,
        string $expected,
    ): void {
        $this->mago($perimeter, $structural, $canary);

        $this->assertFailsWith($expected);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function configurationsThatCheckLess(): iterable
    {
        yield 'no layering' => ['layering = [', 'layers = [', 'could not find `layering = [...]`'];
        yield 'an empty layering' => [
            "    \"JoelButcher\\\\Ledger\\\\Core\",\n    \"JoelButcher\\\\Ledger\\\\Infra\",\n",
            '',
            '`layering` is empty',
        ];
        yield 'a layer with no rule' => [
            'namespace = "JoelButcher\\\\Ledger\\\\Infra"',
            '',
            "no [[guard.perimeter.rules]] entry, so every dependency in them will be reported as unmatched:\n"
                . '  - JoelButcher\Ledger\Infra',
        ];
        yield 'no structural rule' => [
            '[[guard.structural.rules]]',
            '[ignored]',
            'mago.toml has no [[guard.structural.rules]] entry',
        ];
        yield 'a structural rule on a namespace that has gone' => [
            'Core\\\\Events\\\\**',
            'Core\\\\Facts\\\\**',
            'governs no file: src/Core/Facts/ has none',
        ];
        yield 'a structural rule that demands nothing' => ['must-', 'may-', 'cannot verify the structural rule'];
        yield 'a structural rule outside the package' => [
            'on = "JoelButcher\\\\Ledger',
            'on = "Acme\\\\Books',
            "cannot verify the structural rule on 'Acme\\Books\\Core\\Events\\**'",
        ];
    }

    #[Test]
    #[DataProvider('configurationsThatCheckLess')]
    public function aConfigurationThatChecksLessFails(string $search, string $replace, string $expected): void
    {
        $config = Str\replace(self::CONFIG, $search, $replace);
        self::assertNotSame(self::CONFIG, $config, 'The case changes nothing.');
        $this->configure($config);

        $this->assertFailsWith($expected);
    }

    #[Test]
    public function aMissingConfigurationFails(): void
    {
        \unlink("{$this->root}/mago.toml");

        $this->assertFailsWith("could not read {$this->root}/mago.toml");
    }

    private function assertFailsWith(string $expected): void
    {
        [$exit, $output] = $this->guard();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString($expected, $output);
        self::assertStringNotContainsString('all ruled', $output);
    }

    private function configure(string $toml): void
    {
        \file_put_contents("{$this->root}/mago.toml", $toml);
    }

    /**
     * Writes a mago that logs its arguments and answers each kind of run with an exit code and output.
     *
     * @param array{int, string} $perimeter
     * @param array{int, string} $structural
     * @param array{int, string} $canary the structural run over the planted class, in a workspace of its own
     */
    private function mago(
        array $perimeter = [0, self::CLEAN],
        array $structural = [0, self::CLEAN],
        array $canary = [1, self::REFUSED],
    ): void {
        $script = <<<SH
            #!/bin/sh
            echo "$*" >> '{$this->root}/calls.log'
            case "$*" in
                "--workspace {$this->root} guard --perimeter") {$this->answer($perimeter)}
                "--workspace {$this->root} guard --structural") {$this->answer($structural)}
                *) {$this->answer($canary)}
            esac
            SH;

        \file_put_contents("{$this->root}/vendor/bin/mago", $script);
        \chmod("{$this->root}/vendor/bin/mago", 0o755);
    }

    /**
     * @param array{int, string} $run
     */
    private function answer(array $run): string
    {
        return "printf '%s\\n' " . \escapeshellarg($run[1]) . "; exit {$run[0]};;";
    }

    /**
     * @return array{int, string} the exit code, and stdout and stderr together
     */
    private function guard(): array
    {
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/../../tools/run-mago-perimeter.php', $this->root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not run the wrapper.');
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
