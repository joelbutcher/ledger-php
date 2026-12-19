<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

/**
 * The three types the upstream transaction stream holds, stored by
 * {@see ReferencedCodec}.
 */
final readonly class UpstreamPackage implements TransactionTypePackage
{
    public const string NAME = 'acme/upstream-fixtures';

    /**
     * Registers the package with the global registry. Idempotent.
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
        return [new TaxableCharge(), new ServiceFee(), new CreditNote()];
    }

    public function retired(): array
    {
        return [];
    }

    public function codec(): TransactionCodec
    {
        return new ReferencedCodec();
    }
}
