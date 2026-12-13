<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

use App\Core\State\HasStateMachine;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Test-only record for HasStateMachine, shaped like bookings + booking_status_history (spec/02).
 *
 * @property string $id
 * @property string $status
 * @property string|null $note
 */
class KitTicket extends Model
{
    use HasStateMachine, HasUuids;

    protected $table = 'kit_tickets';

    protected $guarded = [];

    public function statusTransitions(): array
    {
        return [
            'open' => ['in_progress', 'cancelled'],
            'in_progress' => ['done', 'cancelled', 'open'],
        ];
    }

    public function statusHistoryTable(): string
    {
        return 'kit_ticket_status_history';
    }

    public function statusHistoryForeignKey(): string
    {
        return 'kit_ticket_id';
    }

    public static function createTables(): void
    {
        DB::statement("CREATE TABLE kit_tickets (
            id uuid PRIMARY KEY,
            status text NOT NULL CHECK (status IN ('open','in_progress','done','cancelled')),
            note text NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        )");
        DB::statement('CREATE TABLE kit_ticket_status_history (
            id uuid PRIMARY KEY,
            kit_ticket_id uuid NOT NULL REFERENCES kit_tickets (id) ON DELETE RESTRICT,
            from_status text NULL,
            to_status text NOT NULL,
            changed_by uuid NULL,
            reason text NULL,
            changed_at timestamptz NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now()
        )');
        DB::statement('CREATE TRIGGER kit_ticket_status_history_append_only BEFORE UPDATE OR DELETE
            ON kit_ticket_status_history FOR EACH ROW EXECUTE FUNCTION core_refuse_change()');
    }

    public static function dropTables(): void
    {
        Schema::dropIfExists('kit_ticket_status_history');
        Schema::dropIfExists('kit_tickets');
    }
}
