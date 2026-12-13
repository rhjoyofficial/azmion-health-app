<?php

declare(strict_types=1);

namespace App\Core\State;

use App\Core\Time\Clock;
use App\Models\User;
use BackedEnum;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Status that moves only along allowed paths, with one history row per move (spec/01 6.1; bookings,
 * consults, orders, complaints, incidents, recording requests).
 *
 * The model declares its map (from => [to, ...]) and its APPEND-ONLY history table, whose columns follow
 * spec/02 booking_status_history: id, <model>_id, from_status, to_status, changed_by, reason, changed_at.
 *
 * transitionTo() locks the row, re-reads the status from the database, checks the map, saves the model
 * (with any other pending changes, for example cancelled_at) and writes the history row, all in one
 * transaction. Assigning the status any other way is refused when the model saves (prevented, not just
 * detected). Limit: a bulk query update (Model::query()->update()) skips Eloquent events, so never move
 * statuses that way; loop transitionTo() instead.
 *
 * @mixin Model
 */
// @phpstan-ignore trait.unused (no app model uses it before the first module; tests/Fixtures/Core/KitTicket does. Remove with the first user.)
trait HasStateMachine
{
    private bool $statusTransitionRunning = false;

    /**
     * Allowed moves: from => list of statuses it may move to. A status with no entry is final.
     *
     * @return array<string, list<string>>
     */
    abstract public function statusTransitions(): array;

    /** The append-only history table of this model, for example "booking_status_history". */
    abstract public function statusHistoryTable(): string;

    public function statusColumn(): string
    {
        return 'status';
    }

    /** Column in the history table that points at this model (default "<model>_id", for example booking_id). */
    public function statusHistoryForeignKey(): string
    {
        return $this->getForeignKey();
    }

    /**
     * Statuses a new record may start in. Default: the first key of the map.
     *
     * @return list<string>
     */
    public function initialStatuses(): array
    {
        $first = array_key_first($this->statusTransitions());

        return $first === null ? [] : [(string) $first];
    }

    public static function bootHasStateMachine(): void
    {
        static::saving(function (self $model): void {
            $column = $model->statusColumn();

            if (! $model->exists) {
                $raw = $model->getAttribute($column);
                $status = $raw === null ? '' : self::statusText($raw);
                if (! in_array($status, $model->initialStatuses(), true)) {
                    throw StatusChangedOutsideTransition::onCreate(static::class, $status);
                }

                return;
            }

            if ($model->isDirty($column) && ! $model->statusTransitionRunning) {
                throw StatusChangedOutsideTransition::onUpdate(static::class);
            }
        });
    }

    public function canMoveStatus(string|BackedEnum $from, string|BackedEnum $to): bool
    {
        return in_array(self::statusText($to), $this->statusTransitions()[self::statusText($from)] ?? [], true);
    }

    /**
     * Where the status may go next from the value this model holds (for showing only possible buttons).
     *
     * @return list<string>
     */
    public function nextStatuses(): array
    {
        return $this->statusTransitions()[self::statusText($this->getAttribute($this->statusColumn()))] ?? [];
    }

    /**
     * Move the status, or throw TransitionRefused and change nothing.
     *
     * @throws TransitionRefused
     */
    public function transitionTo(string|BackedEnum $to, ?string $reason = null, ?User $actor = null): static
    {
        if (! $this->exists) {
            throw new LogicException(static::class.': save the record before moving its status.');
        }

        $to = self::statusText($to);
        $column = $this->statusColumn();
        $attributesBefore = $this->getAttributes();
        $originalBefore = $this->getRawOriginal();

        try {
            $this->getConnection()->transaction(function () use ($to, $reason, $actor, $column): void {
                // The database value under a row lock decides, never a stale copy in memory: two requests
                // moving the same record one after the other cannot both pass the check.
                $current = $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->value($column);
                if ($current === null) {
                    throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
                }
                $current = self::statusText($current);

                if (! $this->canMoveStatus($current, $to)) {
                    throw new TransitionRefused(static::class, $current, $to);
                }

                $now = Container::getInstance()->make(Clock::class)->now();

                // Memory starts from the locked database value, so the save always writes the new status.
                $this->setAttribute($column, $current);
                $this->syncOriginalAttribute($column);
                $this->setAttribute($column, $to);

                $this->statusTransitionRunning = true;
                try {
                    $this->save();
                } finally {
                    $this->statusTransitionRunning = false;
                }

                $this->getConnection()->table($this->statusHistoryTable())->insert([
                    'id' => (string) Str::uuid7($now),
                    $this->statusHistoryForeignKey() => $this->getKey(),
                    'from_status' => $current,
                    'to_status' => $to,
                    'changed_by' => $actor?->getKey(),
                    'reason' => $reason,
                    // With offset and microseconds: never read in the session time zone, never rounded.
                    'changed_at' => $now->format('Y-m-d H:i:s.uP'),
                ]);
            });
        } catch (Throwable $e) {
            // The database rolled back; put the model in memory back as it was before the call.
            $this->setRawAttributes($originalBefore, true);
            $this->setRawAttributes($attributesBefore);

            throw $e;
        }

        return $this;
    }

    private static function statusText(mixed $status): string
    {
        return match (true) {
            $status instanceof BackedEnum => (string) $status->value,
            is_string($status) => $status,
            default => throw new LogicException('A status must be text or a backed enum.'),
        };
    }
}
