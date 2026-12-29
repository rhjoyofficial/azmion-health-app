<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Admin\Models\CmsTopic;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a blog topic no post uses (plan-WP-10 decision 22a); a used one is switched off instead. The look for a link is
 * only for the friendly words; the foreign key is the judge. A post that takes the topic at the same moment holds its row
 * until it commits: the delete waits, then the key refuses it, and that refusal gets the same name. It is caught outside
 * the transaction, because a failed statement ends its transaction. One audit row with what the topic was.
 */
final class DeleteCmsTopic
{
    /** ON DELETE RESTRICT answers 23001 on PostgreSQL 18 where a plain foreign key answers 23503 (like DeleteArea). */
    private const array IN_USE = ['23001', '23503'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @throws CmsRefused topic_in_use
     * @throws StaleWrite also when the topic was deleted meanwhile
     * @throws ModelNotFoundException<CmsTopic>
     */
    public function handle(string $topicId, ?string $version): void
    {
        try {
            CmsTransaction::run(function () use ($topicId, $version): void {
                ETag::check('cms_topics', $topicId, $version);
                $topic = CmsTopic::query()->findOrFail($topicId);
                if (DB::table('cms_entry_topics')->where('topic_id', $topic->id)->exists()) {
                    throw CmsRefused::topicInUse();
                }

                DB::table('cms_topics')->where('id', $topic->id)->delete();
                $this->audit->audit('cms.topic_deleted', $topic, $topic->only(['slug', 'name_bn', 'name_en', 'sort', 'is_active']));
            });
        } catch (QueryException $e) {
            throw in_array((string) $e->getCode(), self::IN_USE, true) && str_contains($e->getMessage(), SetCmsEntryTopics::TOPIC_KEY)
                ? CmsRefused::topicInUse()
                : $e;
        }
    }
}
