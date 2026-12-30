<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Tooling;

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\File;
use Psl\Filesystem;
use Psl\Regex;
use Psl\Str;

/**
 * The ledger has no opinion on where its events are kept: that is the consumer's
 * message repository. So `src/` may not name a database or key-value extension.
 *
 * `mago guard` can't check this. Its perimeter admits PHP as a whole (`@native`),
 * and has no way to take one class or function out of it.
 *
 * The scan reads PHP's own tokens, so a comment or a string that mentions PDO is
 * not a violation, however it is written.
 */
#[CoversNothing]
final class NoStorageInSourceTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../src';

    /**
     * The classes, functions and constants of PHP's storage extensions, by how their names start.
     * PHP ignores case in the first two, so this does too.
     */
    private const string STORAGE = <<<'REGEX'
        /^\\?(
            pdo(_\w+|statement|exception|row)?
            | mysqli?(_\w+)?
            | sqlite(3\w*|_\w+)
            | (pg|pgsql|odbc|oci|sqlsrv|db2|ibase|fbird|cubrid|dba)_\w+
            | ocilob | ocicollection
            | redis\w* | memcached?\w*
            | (pdo|pgsql|odbc|dba|mongodb)\\.+
        )$/ix
        REGEX;

    private const array NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    #[Test]
    public function theSourceNamesNoStorageClassOrFunction(): void
    {
        $offenders = [];

        foreach (self::filesUnder(self::SOURCE) as $path) {
            foreach (self::storageNamesIn(File\read($path)) as $name) {
                $offenders[] = Str\strip_prefix($path, self::SOURCE . '/') . ": {$name}";
            }
        }

        self::assertSame([], $offenders, 'The ledger must leave storage to the message repository.');
    }

    /**
     * Guards the scan itself: a moved directory would otherwise make the check above pass vacuously.
     */
    #[Test]
    public function theScanReadsEveryLayer(): void
    {
        $files = self::filesUnder(self::SOURCE);

        foreach ([
            'Contracts/LedgerId',
            'Core/Events/AccountOpened',
            'Infra/Ledger',
            'Testing/Scenario/AggregateScenario',
        ] as $file) {
            self::assertContains(self::SOURCE . "/{$file}.php", $files);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function plantedSamples(): iterable
    {
        yield 'a fully qualified class' => [
            'final class Probe { public function open(): \PDO { return new \PDO("sqlite::memory:"); } }',
            ['\PDO', '\PDO'],
        ];
        yield 'an import under another name' => ['use PDO as Books; new Books("");', ['PDO']];
        yield 'a grouped import' => ['use \{PDOStatement, DateTimeZone};', ['PDOStatement']];
        yield 'an imported function' => ['use function pg_query;', ['pg_query']];
        yield 'a driver subclass' => ['new \Pdo\Sqlite("sqlite::memory:");', ['\Pdo\Sqlite']];
        yield 'a class constant' => ['echo PDO::ATTR_ERRMODE;', ['PDO']];
        yield 'any case' => ['new pdo(""); MYSQLI_CONNECT();', ['pdo', 'MYSQLI_CONNECT']];
        yield 'mysqli' => ['new mysqli(); mysqli_query($a, "");', ['mysqli', 'mysqli_query']];
        yield 'its result class' => ['fn(mysqli_result $r) => $r;', ['mysqli_result']];
        yield 'SQLite3' => ['new SQLite3(""); fn(\SQLite3Result $r) => $r;', ['SQLite3', '\SQLite3Result']];
        yield 'sqlite functions' => ['sqlite_open("");', ['sqlite_open']];
        yield 'Postgres' => ['\pg_connect(""); fn(PgSql\Connection $c) => $c;', ['\pg_connect', 'PgSql\Connection']];
        yield 'other databases' => [
            'odbc_connect("", "", ""); oci_connect("", ""); sqlsrv_connect(""); db2_connect("", "", "");',
            ['odbc_connect', 'oci_connect', 'sqlsrv_connect', 'db2_connect'],
        ];
        yield 'key-value stores' => [
            'new Redis(); new \Memcached(); dba_open("", "c"); new MongoDB\Driver\Manager();',
            ['Redis', '\Memcached', 'dba_open', 'MongoDB\Driver\Manager'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('plantedSamples')]
    public function aPlantedStorageCallIsFound(string $code, array $expected): void
    {
        self::assertSame($expected, self::storageNamesIn("<?php\n{$code}"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function innocentSamples(): iterable
    {
        yield 'a line comment' => ['// new \PDO() and pg_query()'];
        yield 'a hash comment' => ['# mysqli_query()'];
        yield 'a docblock' => ['/** Never a {@see \PDO}, SQLite3 or mysqli. */ final class Probe {}'];
        yield 'a string' => ['echo "PDO";'];
        yield 'a heredoc' => ["echo <<<TEXT\nnew PDO and mysqli\nTEXT;"];
        yield 'a namespaced class of the same name' => ['new \Acme\PDO();'];
        yield 'a longer word' => ['new PdoFree(); page_open(); $pdo = 1;'];
    }

    #[Test]
    #[DataProvider('innocentSamples')]
    public function aMentionThatUsesNoStorageIsNotFound(string $code): void
    {
        self::assertSame([], self::storageNamesIn("<?php\n{$code}"));
    }

    /**
     * @return list<string> the names as written, in order
     */
    private static function storageNamesIn(string $code): array
    {
        $names = [];

        foreach (PhpToken::tokenize($code) as $token) {
            if (!$token->is(self::NAMES) || !Regex\matches($token->text, self::STORAGE)) {
                continue;
            }

            $names[] = $token->text;
        }

        return $names;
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
            $files = [...$files, ...(Filesystem\is_directory($path) ? self::filesUnder($path) : [$path])];
        }

        return $files;
    }
}
