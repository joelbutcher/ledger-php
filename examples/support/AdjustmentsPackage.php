<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

/**
 * Another package, which tries to register a name {@see RentPackage} retired.
 */
final readonly class AdjustmentsPackage implements TransactionTypePackage
{
    public function name(): string
    {
        return 'acme/adjustments';
    }

    public function types(): array
    {
        return [new RentCorrected()];
    }

    public function retired(): array
    {
        return [];
    }

    public function codec(): TransactionCodec
    {
        return new PostedTransactionCodec();
    }
}
