<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Core\LedgerPayload;

/**
 * A ledger account was referenced for the first time and is now open. Recorded
 * once per account per ledger so the chart's live account set is derivable from
 * the stream. Serialized name: `{prefix}.ledger.account_opened`.
 */
final class AccountOpened implements SerializablePayload
{
    public function __construct(
        public readonly AccountReference $account,
    ) {}

    /**
     * @return array{type: non-empty-string, code: non-empty-string}
     */
    public function toPayload(): array
    {
        return LedgerPayload::accountReference($this->account);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::accountReferenceFrom($payload));
    }
}
