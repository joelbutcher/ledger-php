<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Tests\Unit\Fixtures\NumberedOrigin;
use JoelButcher\Ledger\Tests\Unit\Fixtures\Origin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(Provenance::class)]
final class ProvenanceTest extends TestCase
{
    #[Test]
    public function itCarriesItsTypeAndReference(): void
    {
        $provenance = new Provenance('invoice', 'inv_1');

        self::assertSame('invoice', $provenance->type);
        self::assertSame('inv_1', $provenance->reference);
    }

    #[Test]
    public function anEnumIsStoredAsItsValue(): void
    {
        $provenance = new Provenance(Origin::BankStatement, 'stmt_1');

        self::assertSame('bank_statement', $provenance->type);
    }

    #[Test]
    public function itRejectsAnEmptyReference(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('A provenance reference cannot be empty.');

        new Provenance('invoice', '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedTypes(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Invoice'];
        yield 'a leading underscore' => ['_invoice'];
        yield 'a trailing underscore' => ['invoice_'];
        yield 'a doubled underscore' => ['bank__statement'];
        yield 'a digit' => ['invoice2'];
        yield 'a space' => ['bank statement'];
        yield 'a trailing newline' => ["invoice\n"];
        yield 'a leading newline' => ["\ninvoice"];
    }

    #[Test]
    #[DataProvider('malformedTypes')]
    public function itRejectsATypeThatIsNotLowerSnakeCase(string $type): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage("Provenance type \"{$type}\" must be a lower_snake_case name.");

        new Provenance($type, 'ref_1');
    }

    #[Test]
    public function itRejectsAnEnumWhoseValueIsNotLowerSnakeCase(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Provenance type "1" must be a lower_snake_case name.');

        new Provenance(NumberedOrigin::First, 'ref_1');
    }

    #[Test]
    public function isComparesTheTypeWhetherGivenAsAStringOrAnEnum(): void
    {
        $provenance = new Provenance(Origin::BankStatement, 'stmt_1');

        self::assertTrue($provenance->is('bank_statement'));
        self::assertTrue($provenance->is(Origin::BankStatement));
        self::assertFalse($provenance->is(Origin::Invoice));
        self::assertFalse($provenance->is('invoice'));
    }

    #[Test]
    public function isRefusesAMalformedType(): void
    {
        $this->expectException(InvariantViolationException::class);

        new Provenance('invoice', 'inv_1')->is('Invoice');
    }

    #[Test]
    public function itIsEqualOnlyWhenTypeAndReferenceMatch(): void
    {
        $provenance = new Provenance('invoice', 'inv_1');

        self::assertTrue($provenance->equals(new Provenance(Origin::Invoice, 'inv_1')));
        self::assertFalse($provenance->equals(new Provenance('invoice', 'inv_2')), 'A different reference differs.');
        self::assertFalse($provenance->equals(new Provenance('manual', 'inv_1')), 'A different type differs.');
    }

    #[Test]
    public function itRejectsAReferenceThatIsNotUtf8(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('A provenance reference must be valid UTF-8, or it could not be stored.');

        new Provenance('invoice', "caf\xe9");
    }

    #[Test]
    public function itAcceptsAReferenceInAnyScript(): void
    {
        self::assertSame('請求書-1', new Provenance('invoice', '請求書-1')->reference);
    }
}
