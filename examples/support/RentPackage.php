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
     * An earlier release stored `rent_adjusted`. The type is gone, but its name
     * stays in old streams, so nobody may ever register it for something else.
     */
    public function retired(): array
    {
        return ['rent_adjusted'];
    }

    public function codec(): TransactionCodec
    {
        return new PostedTransactionCodec();
    }
}
