<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Scan;

use FreshetUnusedMedia\Detector\OptionsDetector;
use FreshetUnusedMedia\Detector\PostmetaDetector;

defined('ABSPATH') || exit;

/**
 * The "content has changed since the scan" marker, and what moves it.
 *
 * **What it used to hear (freshet-437).** One hook, `save_post`. A change that
 * reached the database any other way — an importer, a term description, a meta
 * or option write a page builder makes — left the notice quiet, so the screen
 * said the reading was current when it was not. That is the reassuring
 * direction, which is the one this plugin may not be wrong in.
 *
 * **What it hears now.** The writes to each table a detector reads, and nothing
 * else: posts (deletes included), postmeta, options, terms and term meta, user
 * meta, comments and comment meta (`readme.txt`, "Can it be wrong?"). A write to
 * a table no detector reads cannot change a reading, so it is not listened for.
 *
 * **What it deliberately ignores** is one list, EXCLUDED below: this plugin's
 * own rows, rows the detectors never read, and core's high-churn bookkeeping. A
 * marker that fires on every page load is a notice nobody reads, so a key that
 * core rewrites while somebody merely looks at the site stays off it.
 *
 * **One write per request at most.** The hooks only note the time; the option is
 * written once, on `shutdown`. An import that touches ten thousand rows costs
 * one `update_option()`, and the time it records is the last change rather than
 * the first — so a scan that read the site while a long import was still running
 * is told it may be stale.
 *
 * What it still cannot hear is a write that fires no hook: a raw `$wpdb` query,
 * or a plugin's own table. The scan reads the content itself and is unaffected;
 * only this notice is.
 */
final class ContentChanged
{
    public const OPTION = 'freshet_unusedmedia_content_changed_at';

    /**
     * Writes that do not move the marker, per surface. Entries are fnmatch()
     * patterns. Where a detector already skips a row, its own list is spread in
     * rather than copied, so the two cannot drift.
     *
     * - `post_type` — revisions (autosaves are revisions too), attachments (an
     *   upload is not an edit; the rule save_post has always had), and the
     *   oEmbed cache, which core writes on a front-end render.
     * - `post_status` — auto-drafts: "Add New" makes one, and no detector reads it.
     * - `post_meta` — this plugin's own (`_freshet_unusedmedia_*`, written by
     *   every scan); the keys PostmetaDetector skips, which carry `_edit_lock`
     *   and `_edit_last`; the oEmbed cache; and the ping flags cron clears after
     *   a publish.
     * - `option` — this plugin's own, transients, and the options
     *   OptionsDetector skips, `cron` among them; plus core's update locks,
     *   recovery keys and the user count cron refreshes twice a day.
     * - `user_meta` — the keys UserMetaDetector skips (sessions, roles,
     *   `user-settings`) and the editor/dashboard state core rewrites while a
     *   screen is merely open.
     */
    public const EXCLUDED = [
        'post_type' => ['revision', 'attachment', 'oembed_cache'],
        'post_status' => ['auto-draft'],
        'post_meta' => [
            '_freshet_unusedmedia_*',
            ...PostmetaDetector::EXCLUDED_KEYS,
            '_oembed_*',
            '_encloseme',
            '_pingme',
        ],
        'option' => [
            OptionsDetector::OWN_PREFIX . '*',
            '_transient_*',
            '_site_transient_*',
            ...OptionsDetector::EXCLUDED_OPTIONS,
            'auto_updater.lock',
            'core_updater.lock',
            'recovery_keys',
            'user_count',
        ],
        'user_meta' => [
            'session_tokens',
            '*capabilities',
            '*user_level',
            '*user-settings*',
            '*persisted_preferences',
            '*dashboard_quick_press_last_post_id',
            'community-events-location',
        ],
    ];

    /** When content last changed in this request; 0 while nothing has. */
    private int $changedAt = 0;

    public function hooks(): void
    {
        add_action('save_post', [$this, 'post'], 10, 2);
        add_action('deleted_post', [$this, 'post'], 10, 2);

        foreach (['added', 'updated', 'deleted'] as $verb) {
            add_action("{$verb}_post_meta", [$this, 'postMeta'], 10, 3);
            add_action("{$verb}_term_meta", [$this, 'any'], 10, 0);
            add_action("{$verb}_user_meta", [$this, 'userMeta'], 10, 3);
            add_action("{$verb}_comment_meta", [$this, 'any'], 10, 0);
            add_action("{$verb}_option", [$this, 'option'], 10, 1);
        }

        foreach (['created_term', 'edited_term', 'delete_term', 'wp_insert_comment', 'edit_comment', 'deleted_comment', 'wp_set_comment_status'] as $hook) {
            add_action($hook, [$this, 'any'], 10, 0);
        }

        add_action('shutdown', [$this, 'flush']);
    }

    public function post(int $postId, ?\WP_Post $post = null): void
    {
        $post ??= get_post($postId);

        if ($post === null
            || self::excluded('post_type', (string) $post->post_type)
            || self::excluded('post_status', (string) $post->post_status)) {
            return;
        }

        $this->note();
    }

    public function postMeta(mixed $metaId, int $postId, string $key): void
    {
        if (self::excluded('post_meta', $key)) {
            return;
        }

        $type = get_post_type($postId);

        if ($type !== false && self::excluded('post_type', $type)) {
            return;
        }

        $this->note();
    }

    public function userMeta(mixed $metaId, int $userId, string $key): void
    {
        if (!self::excluded('user_meta', $key)) {
            $this->note();
        }
    }

    public function option(string $name): void
    {
        if (!self::excluded('option', $name)) {
            $this->note();
        }
    }

    public function any(): void
    {
        $this->note();
    }

    /** The one write, if anything changed. */
    public function flush(): void
    {
        if ($this->changedAt === 0) {
            return;
        }

        $at = $this->changedAt;
        $this->changedAt = 0;

        update_option(self::OPTION, $at, false);
    }

    public static function excluded(string $surface, string $value): bool
    {
        foreach (self::EXCLUDED[$surface] as $pattern) {
            if (fnmatch($pattern, $value)) {
                return true;
            }
        }

        return false;
    }

    private function note(): void
    {
        $this->changedAt = time();
    }
}
