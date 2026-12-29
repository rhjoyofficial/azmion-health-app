<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: page 1 of an upload that is still open, with its files row (no object in storage).
 *
 * @extends Factory<VaultItemPage>
 */
final class VaultItemPageFactory extends Factory
{
    protected $model = VaultItemPage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'upload_session_id' => UploadSession::factory()->state(['status' => 'reduced']),
            'vault_item_id' => null,
            'page_no' => 1,
            'file_id' => fn (): string => VaultItemFactory::sampleFileId(),
            'width_px' => 1414,
            'height_px' => 2000,
        ];
    }
}
