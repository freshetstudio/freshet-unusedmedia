<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Detector;

use FreshetUnusedMedia\Scan\AttachmentContext;
use FreshetUnusedMedia\Scan\Db;
use FreshetUnusedMedia\Scan\Reference;

defined('ABSPATH') || exit;

/**
 * The core "Uploaded to" relation (post_parent). On its own it is informational
 * only: an attachment record on a post is not a content reference — this is
 * exactly the unreliable signal the plugin exists to correct.
 *
 * It becomes a use where a gallery displays a post's attached images without
 * naming them: a [gallery] shortcode with neither `ids` nor `include` (of the
 * post it sits in, or of the post its `id` names), or a Gallery block set to
 * use the attached images. No ID or filename is written anywhere, so no other
 * detector can see these. Images only, which is all either one displays.
 */
final class AttachedDetector implements DetectorInterface
{
    /** Gallery-bearing posts read per query, so their content is never all held at once. */
    private const PAGE = 200;

    /**
     * Post ID => the places displaying that post's attached images.
     *
     * Read once and kept for an indexed scan, which is as old as its index in
     * any case; Scanner drops it before every scan that asks the site itself.
     *
     * @var array<int, array<int, array{int, string, string}>>|null [object ID, match, confidence]
     */
    private static ?array $galleries = null;

    public static function forget(): void
    {
        self::$galleries = null;
    }

    public function id(): string
    {
        return 'attached';
    }

    public function find(AttachmentContext $ctx): array
    {
        if ($ctx->parentId <= 0) {
            return [];
        }

        $parent = get_post($ctx->parentId);

        if ($parent === null || $parent->post_type === 'revision') {
            return [];
        }

        $refs = [new Reference(
            detector: 'attached',
            objectType: 'post',
            objectId: $ctx->parentId,
            detail: 'post_parent',
            match: 'attached',
            confidence: Reference::INFO,
        )];

        if (!str_starts_with((string) get_post_mime_type($ctx->id), 'image/')) {
            return $refs;
        }

        self::$galleries ??= $this->galleries();

        foreach (self::$galleries[$ctx->parentId] ?? [] as [$objectId, $match, $confidence]) {
            $refs[] = new Reference(
                detector: 'attached',
                objectType: 'post',
                objectId: $objectId,
                detail: $match,
                match: $match,
                confidence: $confidence,
            );
        }

        return $refs;
    }

    /**
     * Every dynamic gallery on the site, keyed by the post whose images it
     * shows. One pass for all of them: [gallery id="N"] can sit on any post, so
     * reading the parent alone would miss it. Post status follows
     * PostContentDetector's rule.
     *
     * @return array<int, array<int, array{int, string, string}>>
     */
    private function galleries(): array
    {
        global $wpdb;

        [$revisionCondition, $revisionParams] = LikePatterns::revisionCondition('p');

        $sql = "SELECT p.ID, p.post_parent, p.post_type, p.post_status, p.post_content
                FROM {$wpdb->posts} p
                WHERE p.post_type <> 'nav_menu_item'
                  AND {$revisionCondition}
                  AND p.post_status <> 'auto-draft'
                  AND (p.post_content LIKE %s OR p.post_content LIKE %s)
                  AND p.ID > %d
                ORDER BY p.ID
                LIMIT %d";

        $needles = [
            '%' . $wpdb->esc_like('[gallery') . '%',
            '%' . $wpdb->esc_like('"dynamicContent"') . '%',
        ];

        $galleries = [];
        $after = 0;

        do {
            $params = array_merge($revisionParams, $needles, [$after, self::PAGE]);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built above, all values bound via prepare().
            $rows = Db::rows($this->id(), $wpdb->get_results($wpdb->prepare($sql, ...$params)));

            foreach ($rows as $row) {
                $after = (int) $row->ID;
                $autosave = $row->post_type === 'revision';
                $host = $autosave ? (int) $row->post_parent : (int) $row->ID;
                $reference = [
                    $host,
                    $autosave ? 'autosave' : 'gallery',
                    $autosave || $row->post_status === 'trash' ? Reference::POSSIBLE : Reference::CONFIRMED,
                ];

                foreach (self::shownPosts((string) $row->post_content, $host) as $postId) {
                    $galleries[$postId][] = $reference;
                }
            }
        } while (count($rows) === self::PAGE);

        return $galleries;
    }

    /**
     * The posts whose attached images this content displays.
     *
     * @param int $host The post the content belongs to.
     * @return int[]
     */
    private static function shownPosts(string $content, int $host): array
    {
        $shown = [];

        preg_match_all('/\[gallery(?![\w-])([^\]]*)\]/', $content, $shortcodes);

        foreach ($shortcodes[1] as $attributes) {
            preg_match_all('/([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\'"\/]+))/', $attributes, $pairs, PREG_SET_ORDER);

            $values = [];

            foreach ($pairs as $pair) {
                $values[strtolower($pair[1])] = implode('', array_slice($pair, 2));
            }

            // A list of its own makes it a static gallery.
            if (empty($values['ids']) && empty($values['include'])) {
                $shown[] = isset($values['id']) ? (int) $values['id'] : $host;
            }
        }

        preg_match_all('/<!--\s+wp:(?:core\/)?gallery\s+(\{[\s\S]*?\})\s+\/?-->/', $content, $blocks);

        foreach ($blocks[1] as $json) {
            $attributes = json_decode($json, true);

            if (($attributes['dynamicContent']['source'] ?? null) === 'core/attached-media') {
                $shown[] = $host;
            }
        }

        return array_unique($shown);
    }
}
