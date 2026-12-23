<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Blog topics (plan-WP-10 decision 22a, CR-21): an admin list of topics, and the topics of a post in the editor's order.
 *
 * - cms_topics: one row per topic with a name in each language. The admin page edits it with the row version, so the
 *   database holds that version (RowVersion::guard).
 * - cms_entry_topics: post and topic, at a place from 1 to 5 (the setting site.post_topics_max is never higher). A post
 *   takes its links along when it goes; a topic that a post uses cannot go.
 * - cms_entry_topics_post_guard: only an entry of kind `post` has topics. No action changes the kind of an entry, so the
 *   link is the only place to look. An entry that does not exist passes here and meets the foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE cms_topics (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                slug text NOT NULL,
                name_bn text NOT NULL,
                name_en text NOT NULL,
                sort integer NOT NULL DEFAULT 0,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT cms_topics_slug_unique UNIQUE (slug),
                CONSTRAINT cms_topics_slug_check CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND char_length(slug) <= 80),
                CONSTRAINT cms_topics_name_bn_check CHECK (btrim(name_bn) <> '' AND char_length(name_bn) <= 60),
                CONSTRAINT cms_topics_name_en_check CHECK (btrim(name_en) <> '' AND char_length(name_en) <= 60),
                CONSTRAINT cms_topics_sort_check CHECK (sort BETWEEN 0 AND 9999)
            );

            CREATE TABLE cms_entry_topics (
                entry_id uuid NOT NULL,
                topic_id uuid NOT NULL,
                position smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT cms_entry_topics_pkey PRIMARY KEY (entry_id, topic_id),
                CONSTRAINT cms_entry_topics_entry_id_position_unique UNIQUE (entry_id, position),
                CONSTRAINT cms_entry_topics_position_check CHECK (position BETWEEN 1 AND 5),
                CONSTRAINT cms_entry_topics_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES cms_entries (id) ON DELETE CASCADE,
                CONSTRAINT cms_entry_topics_topic_id_foreign FOREIGN KEY (topic_id) REFERENCES cms_topics (id) ON DELETE RESTRICT
            );

            -- Q: the posts of one topic; the FK lookup of a topic delete.
            CREATE INDEX cms_entry_topics_topic_id_index ON cms_entry_topics (topic_id);

            CREATE OR REPLACE FUNCTION cms_entry_topics_post_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM cms_entries WHERE id = NEW.entry_id AND kind <> 'post') THEN
                    RAISE EXCEPTION 'cms_entry_topics_post_guard: only a post has topics, entry % is none', NEW.entry_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER cms_entry_topics_post_guard BEFORE INSERT OR UPDATE OF entry_id ON cms_entry_topics
                FOR EACH ROW EXECUTE FUNCTION cms_entry_topics_post_guard();
            SQL);

        RowVersion::guard('cms_topics');
    }

    public function down(): void
    {
        RowVersion::unguard('cms_topics');

        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS cms_entry_topics;
            DROP TABLE IF EXISTS cms_topics;
            DROP FUNCTION IF EXISTS cms_entry_topics_post_guard();
            SQL);
    }
};
