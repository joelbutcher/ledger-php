<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\File;
use Psl\Filesystem;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;

/**
 * Every class is either promised in `docs/stability.md` or marked `@internal`. A new
 * one that is neither fails here, so nothing becomes public API by accident.
 */
#[CoversNothing]
final class PublicApiListTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    #[Test]
    public function theListNamesEveryClassThatIsNotInternal(): void
    {
        self::assertSame(self::publicClasses(self::ROOT . '/src', ''), self::listedClasses());
    }

    /**
     * @param non-empty-string $directory
     *
     * @return list<string> such as `Core\Events\AccountOpened`, sorted
     */
    private static function publicClasses(string $directory, string $namespace): array
    {
        $classes = [];

        foreach (Filesystem\read_directory($directory) as $path) {
            $name = Filesystem\get_filename($path);

            if (Filesystem\is_directory($path)) {
                $classes = [...$classes, ...self::publicClasses($path, "{$namespace}{$name}\\")];

                continue;
            }

            if (!Regex\matches(File\read($path), '/^ \* @internal$/m')) {
                $classes[] = $namespace . $name;
            }
        }

        return Vec\sort($classes);
    }

    /**
     * @return list<string> as {@see publicClasses()} gives them
     */
    private static function listedClasses(): array
    {
        $section =
            Str\before(Str\after(File\read(self::ROOT . '/docs/stability.md'), "\n## The PHP API\n") ?? '', "\n## ")
            ?? '';
        $classes = [];

        foreach (Str\split($section, "\n") as $line) {
            $cells = Regex\first_match($line, '/^\| `(?<namespace>[\w\\\\]+)` \|[^|]*\|(?<classes>[^|]*)\|$/');

            if ($cells === null) {
                continue;
            }

            foreach (Regex\every_match($cells['classes'] ?? '', '/`(?<class>\w+)`/') ?? [] as $match) {
                $classes[] = ($cells['namespace'] ?? '') . '\\' . ($match['class'] ?? '');
            }
        }

        return Vec\sort($classes);
    }
}
