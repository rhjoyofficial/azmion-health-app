<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use App\Modules\Payments\Support\PaperTrouble;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The paper of one basket or one refund, right after the event; and every five minutes all that are missing (plan-WP-13 decision 34).
 * Twice does no harm: a paper that is there is not written again.
 */
final class IssueMissingPapersJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    /** Both null: whatever is missing. */
    public function __construct(public readonly ?string $checkoutId = null, public readonly ?string $refundId = null)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(IssuePaper $issue, MissingPapers $missing): void
    {
        if ($this->checkoutId !== null) {
            $issue->ofBasket($this->checkoutId);
        }
        if ($this->refundId !== null) {
            $issue->ofRefund($this->refundId);
        }
        if ($this->checkoutId === null && $this->refundId === null) {
            self::each($missing->baskets(...), $issue->ofBasket(...));
            self::each($missing->refunds(...), $issue->ofRefund(...));
        }
    }

    /**
     * @param  callable(int, ?string): list<string>  $find
     * @param  callable(string): mixed  $write
     */
    private static function each(callable $find, callable $write): void
    {
        $after = null;
        do {
            $ids = $find(self::AT_ONCE, $after);
            foreach ($ids as $id) {
                try {
                    $write($id);
                } catch (Throwable $e) {
                    // One that fails does not keep back the papers of the others.
                    PaperTrouble::report($id, $e);
                }
                $after = $id;
            }
        } while (count($ids) === self::AT_ONCE);
    }
}
