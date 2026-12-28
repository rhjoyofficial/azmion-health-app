<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\MessageLog;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/** A message one worker has taken: what it needs to ask the service, after the transaction is over. */
final readonly class TakenMessage
{
    public function __construct(
        public string $id,
        public NotifyChannel $channel,
        public string $service,
        public CarbonImmutable $claimedAt,
        #[SensitiveParameter] public string $address = '',
        #[SensitiveParameter] public string $body = '',
    ) {}

    /** The same message seen from its row: enough to write an answer, not to send. */
    public static function ofRow(MessageLog $row): self
    {
        return new self($row->id, NotifyChannel::from($row->channel), (string) $row->provider, $row->claimed_at ?? $row->created_at);
    }
}
