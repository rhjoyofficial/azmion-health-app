<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsTopic;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes a blog topic, or changes its two names, its order and whether the website shows it (plan-WP-10 decision 22a).
 * The slug is set once and never changes: it is part of an address people share. A change is checked against the row
 * version the page showed. One audit row each. No reason and no step-up, like the order of an entry.
 *
 * The look for a taken slug is only for the friendly words; UNIQUE (slug) is the judge. When two people make one slug at
 * once, the second insert waits for the first and then fails, and that failure gets the same words. It is caught outside
 * the transaction, because a failed statement ends its transaction.
 */
final class SaveCmsTopic
{
    /**
     * The stated bound that lets the admin list and the links above the blog stand without pages. Counted before the
     * insert without a lock: two people who each make the 100th topic in the same moment may end at 101, which harms
     * nothing.
     */
    public const int MAX_TOPICS = 100;

    private const string SLUG_KEY = 'cms_topics_slug_unique';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{slug: string, name_bn: string, name_en: string, sort: int}  $values
     *
     * @throws ValidationException on `slug` (taken) or `topic` (the list is full)
     */
    public function create(array $values): CmsTopic
    {
        try {
            return CmsTransaction::run(function () use ($values): CmsTopic {
                if (CmsTopic::query()->count() >= self::MAX_TOPICS) {
                    throw ValidationException::withMessages(['topic' => [Words::get('admin_cms.error.topics_full', ['max' => self::MAX_TOPICS])]]);
                }
                if (CmsTopic::query()->where('slug', $values['slug'])->exists()) {
                    throw self::slugTaken();
                }

                $topic = CmsTopic::query()->create([...$values, 'is_active' => true]);
                $this->audit->audit('cms.topic_created', $topic, [], $topic->only(['slug', 'name_bn', 'name_en', 'sort', 'is_active']));

                return $topic;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), self::SLUG_KEY) ? self::slugTaken() : $e;
        }
    }

    /**
     * @param  array{name_bn: string, name_en: string, sort: int, is_active: bool}  $values
     *
     * @throws StaleWrite also when the topic was deleted meanwhile
     * @throws ModelNotFoundException<CmsTopic>
     */
    public function change(string $topicId, array $values, ?string $version): void
    {
        CmsTransaction::run(function () use ($topicId, $values, $version): void {
            ETag::check('cms_topics', $topicId, $version);
            $topic = CmsTopic::query()->findOrFail($topicId);

            DB::table('cms_topics')->where('id', $topic->id)->update($values);
            ETag::touch('cms_topics', $topic->id);

            $this->audit->audit('cms.topic_changed', $topic, $topic->only(array_keys($values)), $values);
        });
    }

    private static function slugTaken(): ValidationException
    {
        return ValidationException::withMessages(['slug' => [Words::get('admin_cms.error.slug_taken')]]);
    }
}
