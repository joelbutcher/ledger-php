<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AnotherPackage;
use JoelButcher\Ledger\Tests\Contract\Fixtures\FixturePackage;
use JoelButcher\Ledger\Tests\Contract\Fixtures\ForgetfulCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MisnamingCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\NamedType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\NoTypeCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\OtherNamedType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RetiredTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TransferReversal;
use JoelButcher\Ledger\Tests\Contract\Fixtures\UnreadableCodec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;
use Psl\Type\Exception\CoercionException;

#[CoversClass(TransactionTypeRegistry::class)]
#[CoversClass(UnsupportedTransactionType::class)]
final class TransactionTypeRegistryTest extends TestCase
{
    private static function fixtures(): TransactionTypeRegistry
    {
        return TransactionTypeRegistry::empty()->withPackage(new FixturePackage());
    }

    /**
     * @param non-empty-string $id
     */
    private static function transaction(TransactionType $type, string $id = 'txn-1'): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString($id),
            $type,
            Money::of('42.00', 'GBP'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000),
        );
    }

    // --- reading ---------------------------------------------------------------

    private static function memo(string $memo): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-9'),
            new MemoTransfer(),
            Money::of('3.00', 'GBP'),
            $memo,
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function anEmptyRegistryKnowsNoName(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "test_transfer".');

        TransactionTypeRegistry::empty()->named('test_transfer');
    }

    #[Test]
    public function aRegisteredPackageResolvesEachOfItsNamesToItsType(): void
    {
        $registry = self::fixtures();

        self::assertInstanceOf(Transfer::class, $registry->named('test_transfer'));
        self::assertInstanceOf(TransferReversal::class, $registry->named('test_transfer_reversal'));
        self::assertSame('test_transfer', $registry->wireNameOf(new Transfer()));
        self::assertSame('test_transfer_reversal', $registry->wireNameOf(new TransferReversal()));
    }

    #[Test]
    public function aRetiredNameStillResolvesToItsType(): void
    {
        $registry = self::fixtures();

        self::assertInstanceOf(RetiredTransfer::class, $registry->named('test_retired'));
        self::assertSame('test_retired', $registry->wireNameOf(new RetiredTransfer()));
    }

    #[Test]
    public function ownerOfNamesWhoHoldsEachName(): void
    {
        $registry = self::fixtures()->withApplication(new MemoCodec(), new MemoTransfer());

        self::assertSame(FixturePackage::NAME, $registry->ownerOf('test_transfer'));
        self::assertSame(FixturePackage::NAME, $registry->ownerOf('test_retired'));
        self::assertSame('application', $registry->ownerOf('x_memo_transfer'));
        self::assertNull($registry->ownerOf('nothing_here'));
    }

    #[Test]
    public function registeringReturnsANewRegistryAndLeavesTheOriginalAlone(): void
    {
        $empty = TransactionTypeRegistry::empty();
        $empty->withPackage(new FixturePackage());

        self::assertNull($empty->ownerOf('test_transfer'));
    }

    // --- the write side ----------------------------------------------------------

    #[Test]
    public function aTypeWhoseNameIsUnregisteredCannotBeWritten(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . NamedType::class
            . ' cannot be recorded: its wire name "never_registered" is not registered, so the fact could not be '
            . 'replayed.',
        );

        self::fixtures()->wireNameOf(new NamedType('never_registered'));
    }

    #[Test]
    public function aTypeWhoseNameBelongsToAnotherClassCannotBeWritten(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . NamedType::class
            . ' cannot be recorded: its wire name "test_transfer" is registered to '
            . Transfer::class
            . ', so the fact would replay as that type.',
        );

        self::fixtures()->wireNameOf(new NamedType('test_transfer'));
    }

    #[Test]
    public function aFactItsCodecSupportsIsRecordableAsTheCopyReplayWillRead(): void
    {
        $fact = self::transaction(new Transfer());
        $recordable = self::fixtures()->assertRecordable($fact);

        self::assertNotSame($fact, $recordable);
        self::assertSame(self::fixtures()->encode($fact), self::fixtures()->encode($recordable));
    }

    #[Test]
    public function aFactOfARetiredTypeIsNotRecordable(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . RetiredTransfer::class
            . ' cannot be recorded: its wire name "test_retired" is retired by '
            . FixturePackage::NAME
            . '. Facts already stored under it can still be read.',
        );

        self::fixtures()->assertRecordable(self::transaction(new RetiredTransfer()));
    }

    #[Test]
    public function aFactWhosePayloadJsonCannotHoldIsNotRecordable(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'The codec '
            . MemoCodec::class
            . ' registered for the transaction type wire name "x_memo_transfer" cannot store the fact: it wrote a '
            . 'payload that cannot be stored as JSON (Malformed UTF-8 characters, possibly incorrectly encoded.).',
        );

        TransactionTypeRegistry::empty()
            ->withApplication(new MemoCodec(), new MemoTransfer())
            ->assertRecordable(
                new MemoTransaction(
                    TransactionId::fromString('txn-9'),
                    new MemoTransfer(),
                    Money::of('3.00', 'GBP'),
                    "caf\xe9",
                    Instant::of(1_750_000_000),
                ),
            );
    }

    /**
     * Such a fact would be stored without complaint, and the ledger would then fail
     * to load.
     */
    #[Test]
    public function aFactItsCodecCannotReadBackIsNotRecordable(): void
    {
        $registry = TransactionTypeRegistry::empty()->withApplication(new UnreadableCodec(), new MemoTransfer());

        try {
            $registry->assertRecordable(self::memo('a memo'));
            self::fail('A fact its codec cannot read back must be refused.');
        } catch (UnsupportedTransactionType $refusal) {
            self::assertSame(
                'The codec '
                . UnreadableCodec::class
                . ' registered for the transaction type wire name "x_memo_transfer" cannot store the fact: it cannot '
                . 'read back the payload it wrote (decode() is not written yet).',
                $refusal->getMessage(),
            );
            self::assertSame('decode() is not written yet', $refusal->getPrevious()?->getMessage());
        }
    }

    #[Test]
    public function aFactItsCodecReadsBackDifferentlyIsNotRecordable(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'The codec '
            . ForgetfulCodec::class
            . ' registered for the transaction type wire name "x_memo_transfer" cannot store the fact: the fact it '
            . 'reads back encodes to a different payload, so replay would change it.',
        );

        TransactionTypeRegistry::empty()
            ->withApplication(new ForgetfulCodec(), new MemoTransfer())
            ->assertRecordable(self::memo('a memo'));
    }

    #[Test]
    public function aFactOfAnUnregisteredTypeIsNotRecordable(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('is not registered');

        self::fixtures()->assertRecordable(self::transaction(new NamedType('never_registered')));
    }

    #[Test]
    public function aFactItsCodecDoesNotSupportIsNotRecordable(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'The codec '
            . MemoCodec::class
            . ' registered for the transaction type wire name "x_memo_transfer" cannot store the fact: it does not '
            . 'support '
            . PostedTransaction::class
            . '.',
        );

        self::fixtures()
            ->withApplication(new MemoCodec(), new MemoTransfer())
            ->assertRecordable(self::transaction(new MemoTransfer()));
    }

    #[Test]
    public function encodingWritesTheCodecsPayload(): void
    {
        self::assertSame(
            [
                'id' => 'txn-1',
                'type' => 'test_transfer_reversal',
                'money' => ['amount' => '42.00', 'currency' => 'GBP'],
                'provenance' => ['type' => 'invoice', 'reference' => 'inv_1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            self::fixtures()->encode(self::transaction(new TransferReversal())),
        );
    }

    #[Test]
    public function encodingAFactItsCodecDoesNotSupportIsRefused(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('it does not support ' . PostedTransaction::class);

        self::fixtures()
            ->withApplication(new MemoCodec(), new MemoTransfer())
            ->encode(self::transaction(new MemoTransfer()));
    }

    #[Test]
    public function encodingIsRefusedWhenTheCodecWritesAnotherTypeName(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'The codec '
            . MisnamingCodec::class
            . ' registered for the transaction type wire name "test_odd" cannot store the fact: it wrote a payload '
            . 'whose "type" is not that wire name, so the fact would not replay as itself.',
        );

        TransactionTypeRegistry::empty()
            ->withPackage(new AnotherPackage('acme/odd', [new NamedType('test_odd')], [], new MisnamingCodec()))
            ->encode(self::transaction(new NamedType('test_odd')));
    }

    #[Test]
    public function encodingIsRefusedWhenTheCodecWritesNoTypeAtAll(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('whose "type" is not that wire name');

        TransactionTypeRegistry::empty()
            ->withPackage(new AnotherPackage('acme/odd', [new NamedType('test_odd')], [], new NoTypeCodec()))
            ->encode(self::transaction(new NamedType('test_odd')));
    }

    // --- the read side -------------------------------------------------------------

    #[Test]
    public function decodingHandsThePayloadAndTheResolvedTypeToThatNamesCodec(): void
    {
        $registry = self::fixtures()->withApplication(new MemoCodec(), new MemoTransfer());
        $memo = new MemoTransaction(
            TransactionId::fromString('txn-9'),
            new MemoTransfer(),
            Money::of('3.00', 'GBP'),
            'a memo',
            Instant::of(1_750_000_000),
        );

        $decoded = $registry->decode($registry->encode($memo));

        self::assertInstanceOf(MemoTransaction::class, $decoded);
        self::assertSame('a memo', $decoded->memo);
        self::assertInstanceOf(MemoTransfer::class, $decoded->type);

        $posted = $registry->decode($registry->encode(self::transaction(new TransferReversal())));

        self::assertInstanceOf(PostedTransaction::class, $posted);
        self::assertInstanceOf(TransferReversal::class, $posted->type);
    }

    #[Test]
    public function aFactStoredBeforeItsTypeWasRetiredReadsBackAsItWas(): void
    {
        $before = TransactionTypeRegistry::empty()->withPackage(
            new AnotherPackage('acme/ledger-fixtures', [new RetiredTransfer()]),
        );
        $stored = $before->encode(self::transaction(new RetiredTransfer()));

        $after = self::fixtures();
        $replayed = $after->decode($stored);

        self::assertEquals(self::transaction(new RetiredTransfer()), $replayed);
        self::assertSame($stored, $after->encode($replayed));
    }

    #[Test]
    public function aRetiredTypeIsReadThroughTheCodecOfThePackageThatRetiredIt(): void
    {
        $registry = self::fixtures()
            ->withPackage(new AnotherPackage('acme/memos', [], [new NamedType('test_memo')], new MemoCodec()));
        $memo = new MemoTransaction(
            TransactionId::fromString('txn-9'),
            new NamedType('test_memo'),
            Money::of('3.00', 'GBP'),
            'a memo',
            Instant::of(1_750_000_000),
        );

        self::assertEquals($memo, $registry->decode($registry->encode($memo)));
    }

    #[Test]
    public function decodingAnUnknownNameIsRefused(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "transfer".');

        self::fixtures()->decode(['type' => 'transfer']);
    }

    #[Test]
    public function decodingAPayloadWithNoTypeIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        self::fixtures()->decode(['id' => 'txn-1']);
    }

    #[Test]
    public function decodingSomethingThatIsNotAPayloadIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        self::fixtures()->decode('test_transfer');
    }

    // --- rule 1: the grammar --------------------------------------------------------

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function malformedNames(): iterable
    {
        yield 'upper case' => ['Transfer'];
        yield 'a digit' => ['transfer2'];
        yield 'a leading underscore' => ['_transfer'];
        yield 'a trailing underscore' => ['transfer_'];
        yield 'a doubled underscore' => ['test__transfer'];
        yield 'a hyphen' => ['test-transfer'];
        yield 'a trailing newline' => ["transfer\n"];
        yield 'a leading newline' => ["\ntransfer"];
    }

    /**
     * @param non-empty-string $name
     */
    #[Test]
    #[DataProvider('malformedNames')]
    public function aPackageNameMustBeLowerSnakeCase(string $name): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Transaction type wire name \"{$name}\" for " . NamedType::class . ' must be a lower_snake_case name.',
        );

        TransactionTypeRegistry::empty()->withPackage(new AnotherPackage('acme/bad', [new NamedType($name)]));
    }

    /**
     * @param non-empty-string $name
     */
    #[Test]
    #[DataProvider('malformedNames')]
    public function anApplicationNameMustBeLowerSnakeCase(string $name): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('must be a lower_snake_case name.');

        TransactionTypeRegistry::empty()->withApplication(new PostedTransactionCodec(), new NamedType('x_' . $name));
    }

    /**
     * @param non-empty-string $name
     */
    #[Test]
    #[DataProvider('malformedNames')]
    public function aRetiredNameMustBeLowerSnakeCase(string $name): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Retired wire name \"{$name}\" declared by acme/bad must be a lower_snake_case name.",
        );

        TransactionTypeRegistry::empty()->withPackage(
            new AnotherPackage('acme/bad', [new Transfer()], [new NamedType($name)]),
        );
    }

    // --- rule 2: the application prefix ---------------------------------------------------

    #[Test]
    public function aPackageNameMayNotUseTheApplicationPrefix(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "x_transfer" for '
            . NamedType::class
            . ' must not start with "x_": that prefix is reserved for applications, so acme/bad must choose another.',
        );

        TransactionTypeRegistry::empty()->withPackage(new AnotherPackage('acme/bad', [new NamedType('x_transfer')]));
    }

    #[Test]
    public function aPackageNameMayStartWithAnXThatIsNotThePrefix(): void
    {
        $registry = TransactionTypeRegistry::empty()->withPackage(new AnotherPackage('acme/x', [
            new NamedType('xenon'),
        ]));

        self::assertInstanceOf(NamedType::class, $registry->named('xenon'));
    }

    #[Test]
    public function anApplicationNameMustUseTheApplicationPrefix(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "xenon" for '
            . NamedType::class
            . ' must start with "x_": that prefix is what keeps application names apart from package names.',
        );

        TransactionTypeRegistry::empty()->withApplication(new PostedTransactionCodec(), new NamedType('xenon'));
    }

    #[Test]
    public function theApplicationPrefixIsPinned(): void
    {
        self::assertSame('x_', TransactionTypeRegistry::APPLICATION_PREFIX);
    }

    // --- rule 3: retired names ---------------------------------------------------------

    #[Test]
    public function noPackageMayRegisterANameAnotherPackageRetired(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "test_retired" for '
            . NamedType::class
            . ' is retired by '
            . FixturePackage::NAME
            . ' and can never be registered again.',
        );

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [new NamedType('test_retired')]));
    }

    #[Test]
    public function aPackageMayNotRegisterANameItRetiresItself(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('is retired by acme/confused');

        TransactionTypeRegistry::empty()->withPackage(
            new AnotherPackage('acme/confused', [new NamedType('test_gone')], [new NamedType('test_gone')]),
        );
    }

    #[Test]
    public function aPackageMayNotRetireANameAlreadyRegistered(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'acme/late retires the wire name "test_transfer", but it is registered to '
            . Transfer::class
            . ' by '
            . FixturePackage::NAME
            . '.',
        );

        self::fixtures()
            ->withPackage(
                new AnotherPackage(
                    'acme/late',
                    [new NamedType('test_late')],
                    [
                        new OtherNamedType('test_transfer'),
                    ],
                ),
            );
    }

    #[Test]
    public function aPackageMayNotRetireItsOwnTypeInALaterRegistration(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('acme/late retires the wire name "test_transfer", but it is registered to');

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [], [new Transfer()]));
    }

    #[Test]
    public function twoClassesMayNotBeRetiredUnderOneName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('acme/late retires the wire name "test_retired", but it is registered to '
        . RetiredTransfer::class);

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [], [new NamedType('test_retired')]));
    }

    #[Test]
    public function oneClassMayNotBeRetiredUnderAnotherName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('is registered more than once, under "test_a" and "test_b"');

        TransactionTypeRegistry::empty()
            ->withPackage(new AnotherPackage('acme/one', [new NamedType('test_a')]))
            ->withPackage(new AnotherPackage('acme/two', [], [new NamedType('test_b')]));
    }

    #[Test]
    public function aTypeRetiredTwiceStaysWithTheFirstPackageAndTheRestAreStillRetired(): void
    {
        $registry = self::fixtures()
            ->withPackage(
                new AnotherPackage(
                    'acme/late',
                    [new NamedType('test_late')],
                    [
                        new RetiredTransfer(),
                        new OtherNamedType('test_older'),
                    ],
                ),
            );

        self::assertSame(FixturePackage::NAME, $registry->ownerOf(FixturePackage::RETIRED));
        self::assertSame('acme/late', $registry->ownerOf('test_older'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('is retired by ' . FixturePackage::NAME . ' and can never');

        $registry->withPackage(new AnotherPackage('acme/later', [new NamedType(FixturePackage::RETIRED)]));
    }

    // --- rule 4: one class, one name ------------------------------------------------------

    #[Test]
    public function twoClassesMayNotClaimOneName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "test_transfer" is claimed by both '
            . Transfer::class
            . ' ('
            . FixturePackage::NAME
            . ') and '
            . OtherNamedType::class
            . ' (acme/late).',
        );

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [new OtherNamedType('test_transfer')]));
    }

    #[Test]
    public function oneClassMayNotTakeTwoNames(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type ' . NamedType::class . ' is registered more than once, under "test_a" and "test_b".',
        );

        TransactionTypeRegistry::empty()->withPackage(new AnotherPackage('acme/twice', [
            new NamedType('test_a'),
            new NamedType('test_b'),
        ]));
    }

    #[Test]
    public function oneClassMayNotTakeTwoNamesAcrossRegistrations(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('is registered more than once, under "test_a" and "test_c"');

        TransactionTypeRegistry::empty()
            ->withPackage(new AnotherPackage('acme/one', [new OtherNamedType('test_z'), new NamedType('test_a')]))
            ->withPackage(new AnotherPackage('acme/two', [new NamedType('test_c')]));
    }

    // --- registration only adds, and rule 5: one codec per type ------------------------------------------------------

    #[Test]
    public function registeringTheSamePackageTwiceChangesNothing(): void
    {
        $once = self::fixtures();
        $twice = $once->withPackage(new FixturePackage());

        self::assertEquals($once, $twice);
    }

    #[Test]
    public function registeringTheSameApplicationTypeTwiceChangesNothing(): void
    {
        $once = TransactionTypeRegistry::empty()->withApplication(new MemoCodec(), new MemoTransfer());
        $twice = $once->withApplication(new MemoCodec(), new MemoTransfer());

        self::assertEquals($once, $twice);
        self::assertSame('application', $twice->ownerOf('x_memo_transfer'));
    }

    /**
     * Keeping the first codec without a word would leave the second registrant to
     * discover from stored payloads that theirs was never used.
     */
    #[Test]
    public function aRegisteredTypeMayNotBeRegisteredAgainWithAnotherCodec(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . Transfer::class
            . ' is already stored by '
            . PostedTransactionCodec::class
            . ' (registered by '
            . FixturePackage::NAME
            . '), so acme/late cannot register it with '
            . MemoCodec::class
            . '.',
        );

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [new Transfer()], [], new MemoCodec()));
    }

    #[Test]
    public function aRetiredTypeMayNotBeRetiredAgainWithAnotherCodec(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type ' . RetiredTransfer::class . ' is already stored by ' . PostedTransactionCodec::class,
        );

        self::fixtures()->withPackage(new AnotherPackage('acme/late', [], [new RetiredTransfer()], new MemoCodec()));
    }

    #[Test]
    public function aTypeListedTwiceInOneApplicationRegistrationIsRefused(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type ' . MemoTransfer::class . ' is listed more than once in the registration by application.',
        );

        TransactionTypeRegistry::empty()->withApplication(new MemoCodec(), new MemoTransfer(), new MemoTransfer());
    }

    #[Test]
    public function aTypeListedTwiceInOnePackageIsRefusedEvenWhenAlreadyRegistered(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type ' . Transfer::class . ' is listed more than once in the registration by acme/twice.',
        );

        self::fixtures()->withPackage(new AnotherPackage('acme/twice', [new Transfer(), new Transfer()]));
    }

    #[Test]
    public function aPackageCannotRetireAnApplicationName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Retired wire name "x_memo_transfer" declared by acme/greedy must not start with "x_": that prefix '
            . 'belongs to applications, so no package can retire it.',
        );

        TransactionTypeRegistry::empty()->withPackage(new AnotherPackage('acme/greedy', [], [new MemoTransfer()]));
    }

    #[Test]
    public function aRegistrationThatRepeatsARegisteredTypeStillAddsItsNewOnes(): void
    {
        $registry = self::fixtures()->withPackage(new AnotherPackage('acme/more', [
            new Transfer(),
            new NamedType('test_more'),
        ]));

        self::assertInstanceOf(NamedType::class, $registry->named('test_more'));
        self::assertSame(FixturePackage::NAME, $registry->ownerOf('test_transfer'));
    }

    #[Test]
    public function aLaterRegistrationAddsBesideTheEarlierOnes(): void
    {
        $registry = self::fixtures()->withPackage(new AnotherPackage('acme/more', [new NamedType('test_more')]));

        self::assertInstanceOf(Transfer::class, $registry->named('test_transfer'));
        self::assertInstanceOf(NamedType::class, $registry->named('test_more'));
        self::assertSame('acme/more', $registry->ownerOf('test_more'));
    }

    // --- the global registry ---------------------------------------------------------------

    #[Test]
    public function theGlobalRegistryIsOneSharedInstance(): void
    {
        self::assertSame(TransactionTypeRegistry::global(), TransactionTypeRegistry::global());
    }

    #[Test]
    public function registeringIntoTheGlobalRegistryMakesTheNamesReadable(): void
    {
        TransactionTypeRegistry::registerPackage(new FixturePackage());
        TransactionTypeRegistry::registerApplication(new MemoCodec(), new MemoTransfer());

        self::assertInstanceOf(Transfer::class, TransactionTypeRegistry::global()->named('test_transfer'));
        self::assertInstanceOf(MemoTransfer::class, TransactionTypeRegistry::global()->named('x_memo_transfer'));
    }

    #[Test]
    public function aRefusedGlobalRegistrationLeavesTheGlobalRegistryAsItWas(): void
    {
        TransactionTypeRegistry::registerPackage(new FixturePackage());
        $before = TransactionTypeRegistry::global();

        try {
            TransactionTypeRegistry::registerPackage(new AnotherPackage('acme/bad', [new NamedType('Bad')]));
            self::fail('A malformed name must be refused.');
        } catch (InvariantViolationException) {
            self::assertSame($before, TransactionTypeRegistry::global());
        }
    }
}
