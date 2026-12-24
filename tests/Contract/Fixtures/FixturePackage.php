<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

/**
 * The test suite's own transaction-type package: {@see Transfer} and
 * {@see TransferReversal}, stored by {@see PostedTransactionCodec}, with one
 * retired type, {@see RetiredTransfer}.
 */
final readonly class FixturePackage implements TransactionTypePackage
{
    public const string NAME = 'acme/ledger-fixtures';

    public const string RETIRED = 'test_retired';

    /**
     * Registers the package with the global registry. Idempotent, so every test
     * that reaches the global registry may call it.
     */
    public static function register(): void
    {
        TransactionTypeRegistry::registerPackage(new self());
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function types(): array
    {
        return [new Transfer(), new TransferReversal()];
    }

    public function retired(): array
    {
        return [new RetiredTransfer()];
    }

    public function codec(): TransactionCodec
    {
        return new PostedTransactionCodec();
    }
}
