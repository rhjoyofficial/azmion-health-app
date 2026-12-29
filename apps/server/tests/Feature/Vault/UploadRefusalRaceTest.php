<?php

declare(strict_types=1);

use App\Modules\Vault\Actions\Uploads\StoreUploadPage;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\UploadRefused;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\UploadPictures;

/*
 * Two requests end one upload at the same moment, on two connections with real commits. The first one holds the session
 * row, already written and not yet committed; it commits only when it sees the second one waiting for that row, so the
 * order is held by the database and not by a pause.
 */

it('lets one of two requests end the upload; the other writes no second audit row', function (): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-upload-refusal-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function (): array {
            app(SettingDefinitionSeeder::class)->run();
            $session = UploadSession::factory()->create();
            $db = config('database.connections.'.DB::getDefaultConnection());
            $first = pg_connect("host={$db['host']} port={$db['port']} dbname={$db['database']} user={$db['username']} password='{$db['password']}'");
            $second = (int) DB::scalar('SELECT pg_backend_pid()');
            pg_query($first, 'BEGIN');
            pg_query($first, "UPDATE upload_sessions SET status = 'refused', refuse_reason = 'image_unreadable' WHERE id = '{$session->id}'");
            pg_send_query($first, <<<SQL
                DO \$\$
                BEGIN
                    FOR try IN 1..500 LOOP
                        IF cardinality(pg_blocking_pids({$second})) > 0 THEN RETURN; END IF;
                        PERFORM pg_sleep(0.01);
                    END LOOP;
                    RAISE EXCEPTION 'the second request never waited';
                END \$\$;
                COMMIT;
                SQL);

            $reason = null;
            $errors = '';
            try {
                app(StoreUploadPage::class)->handle($session, 1, UploadPictures::upload('not a picture'));
            } catch (UploadRefused $refused) {
                $reason = $refused->reason;
                while (($result = pg_get_result($first)) !== false) {
                    $errors .= pg_result_error($result);
                }
            } finally {
                // However this ends, nothing may go on holding the row: the clean-up needs it.
                pg_cancel_query($first);
                pg_close($first);
            }

            return [
                'errors' => $errors,
                'told' => $reason,
                'kept' => UploadSession::query()->findOrFail($session->id)->refuse_reason,
                'audits' => DB::table('audit_logs')->where('action', 'vault.upload.refused')->where('subject_id', $session->id)->count(),
            ];
        });

        expect($seen)->toBe(['errors' => '', 'told' => 'wrong_type', 'kept' => 'image_unreadable', 'audits' => 0]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, array_column(require database_path('data/settings-catalogue.php'), 'key'));
    }
});
