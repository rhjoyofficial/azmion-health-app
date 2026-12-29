<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Calls\Actions\Papers\KeepPaper;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\StoredPage;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\RacePair;
use Tests\Support\VaultPapers;

/*
 * A paper beside a call (plan-WP-16 decision 19) with the REAL Action on two connections that commit: the picture takes seconds to come
 * and to be drawn, and the consult may be over when it is ready.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair);
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

it('takes no paper any more when the consult is called off in the same moment', function (string $level): void {
    $scene = $this->scene;
    [$upload, $page] = $this->pair->committed(function () use ($scene): array {
        $upload = UploadSession::factory()->create(['person_id' => $scene->person->id, 'user_id' => $scene->patient->id, 'page_count' => 1]);
        $file = StoredFile::query()->findOrFail(VaultPapers::row($scene->person->id));

        return [$upload->id, new StoredPage($file, 900, 1200)];
    });
    $answer = $this->pair->raceThenAgain($level,
        fn () => DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'cancelled']),
        function () use ($scene, $upload, $page): string {
            app()->forgetScopedInstances();

            return app(KeepPaper::class)->handle($scene->patient, $scene->consultId, $upload, $page)->item->id;
        },
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'chat_closed'])
        ->and($this->pair->on(fn (): array => [VaultItem::query()->count(), DB::table('call_messages')->count()]))->toBe([0, 0]);
})->with(RacePair::LEVELS);
