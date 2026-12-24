<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

/**
 * A small transaction-type package, as a library built on the ledger would ship
 * one: rent charged to a tenant, and rent given back.
 */
final readonly class RentPackage implements TransactionTypePackage
{
    public function name(): string
    {
        return 'acme/rent';
    }

    public function types(): array
    {
        return [new RentCharged(), new RentReturned()];
    }

    /**
     * An earlier release recorded `rent_adjusted`. Nobody can record it any more,
     * but old ledgers still hold its facts, so the type stays here to read them.
     */
    public function retired(): array
    {
        return [new RentAdjusted()];
    }

    public function codec(): TransactionCodec
    {
        return new PostedTransactionCodec();
    }
}
