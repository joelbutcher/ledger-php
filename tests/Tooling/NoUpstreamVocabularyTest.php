<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\File;
use Psl\Filesystem;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;

/**
 * The ledger is a plain double-entry ledger, and it must read as one.
 *
 * It was extracted from a package with a vocabulary of its own, and it is used by
 * packages that keep theirs. None of that vocabulary may leak in: not into the
 * code, which would couple the ledger to one consumer, and not into the docs,
 * tests or examples, which would teach readers that the ledger means more than
 * it does. PHPStan and mago do not resolve `@see` links in docblocks, so a stray
 * reference there would otherwise go unnoticed.
 *
 * Two checks:
 *
 * - the upstream package's name, in any case, anywhere in `src/`, `tests/`,
 *   `features/`, `examples/`, `docs/` or the README, except in the README's
 *   "used by" paragraph;
 * - the upstream package's identifiers, case-sensitively, anywhere in `src/`.
 *
 * The forbidden words are assembled rather than written out, so this file does
 * not trip its own check.
 */
#[CoversNothing]
final class NoUpstreamVocabularyTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../';

    /** The scanned directories. */
    private const array DIRECTORIES = ['src', 'tests', 'features', 'examples', 'docs'];

    /** The README paragraph allowed to name the upstream package: it starts with this marker. */
    private const string USED_BY_MARKER = '<!-- used-by -->';

    /** Identifiers that belong to the upstream package's vocabulary, never to the ledger's code. */
    private const array SOURCE_IDENTIFIERS = [
        'Order',
        'Payment',
        'Refund',
        'Lender',
        'Gateway',
        'Principal',
        'Agency',
        'Chargeback',
        'Settlement',
        'Provider',
        'ExternalRef',
        'TaxTotal',
    ];

    private static function upstreamName(): string
    {
        return Str\join(['bill', 'ing'], '');
    }

    #[Test]
    public function noScannedFileNamesTheUpstreamPackage(): void
    {
        $pattern = '/' . self::upstreamName() . '/i';
        $offenders = [];

        foreach (self::scannedFiles() as $path) {
            if (!Regex\matches(File\read($path), $pattern)) {
                continue;
            }

            $offenders[] = Str\strip_prefix($path, self::ROOT);
        }

        self::assertSame([], $offenders, 'These files name the upstream package.');
    }

    #[Test]
    public function theReadmeNamesTheUpstreamPackageOnlyInItsUsedByParagraph(): void
    {
        $paragraphs = Str\split(File\read(self::ROOT . 'README.md'), "\n\n");
        $outside = Vec\filter(
            $paragraphs,
            static fn(string $paragraph): bool => (
                !Str\starts_with($paragraph, self::USED_BY_MARKER)
                && Regex\matches($paragraph, '/' . self::upstreamName() . '/i')
            ),
        );

        self::assertSame([], Vec\values($outside));
        self::assertCount(
            1,
            Vec\filter($paragraphs, static fn(string $p): bool => Str\starts_with($p, self::USED_BY_MARKER)),
            'The README has exactly one used-by paragraph.',
        );
    }

    #[Test]
    public function theSourceUsesNoneOfTheUpstreamIdentifiers(): void
    {
        $offenders = [];

        foreach (self::scannedFiles(['src']) as $path) {
            $contents = File\read($path);

            foreach (self::SOURCE_IDENTIFIERS as $identifier) {
                if (!Str\contains($contents, $identifier)) {
                    continue;
                }

                $offenders[] = Str\strip_prefix($path, self::ROOT) . ': ' . $identifier;
            }
        }

        self::assertSame([], $offenders, 'The source uses identifiers from the upstream vocabulary.');
    }

    /**
     * Guards the scan itself: a moved directory would otherwise make every check
     * above pass vacuously.
     */
    #[Test]
    public function theScanReadsEveryDirectory(): void
    {
        foreach (self::DIRECTORIES as $directory) {
            self::assertNotSame([], self::scannedFiles([$directory]), "Nothing was scanned under {$directory}/.");
        }

        self::assertContains(self::ROOT . 'src/Infra/Ledger.php', self::scannedFiles(['src']));
    }

    /**
     * @param list<string> $directories
     *
     * @return list<non-empty-string>
     */
    private static function scannedFiles(array $directories = self::DIRECTORIES): array
    {
        $files = [];

        foreach ($directories as $directory) {
            $files = [...$files, ...self::filesUnder(self::ROOT . $directory)];
        }

        return $files;
    }

    /**
     * @param non-empty-string $directory
     *
     * @return list<non-empty-string>
     */
    private static function filesUnder(string $directory): array
    {
        $files = [];

        foreach (Filesystem\read_directory($directory) as $path) {
            if (Filesystem\is_directory($path)) {
                $files = [...$files, ...self::filesUnder($path)];

                continue;
            }

            $files[] = $path;
        }

        return $files;
    }
}
