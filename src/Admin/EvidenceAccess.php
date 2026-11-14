<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Admin;

use FreshetUnusedMedia\Scan\Reference;

defined('ABSPATH') || exit;

/**
 * What the viewer of an evidence panel may be shown, and how often a viewer
 * who is not an administrator may ask the site for a fresh answer.
 *
 * The panels are drawn for anyone who can upload files, because an Author
 * deciding whether to replace their own image is a fair use of them. But the
 * detectors read the whole site — private posts, drafts, pending comments,
 * user profiles, options — and a reference is only worth printing to someone
 * who could have opened the place it names. So an administrator (the
 * capability the scan and the delete already require) sees every line; anyone
 * else sees a line only where WordPress would let them read the thing it
 * points at, and never the name of a meta key or an option.
 *
 * What is withheld is not hidden: the panel says how many references it left
 * out, so a file that is in use never reads as unused to someone who simply
 * cannot see where.
 */
final class EvidenceAccess
{
    /** The capability of the screen that acts on a verdict. */
    public const ADMIN_CAP = 'manage_options';

    /**
     * Fresh checks a non-administrator may run per window. Each one is the
     * full detector set for one file with the index bypassed, so the budget
     * is what stops a loop of requests becoming a load lever. Generous enough
     * that clicking down a page of the media list never meets it.
     */
    public const CHECK_BUDGET = 30;
    public const CHECK_WINDOW = 600;

    private const BUDGET_TRANSIENT = 'freshet_unusedmedia_checks_';

    public static function isAdmin(): bool
    {
        return current_user_can(self::ADMIN_CAP);
    }

    /** Whether this viewer may see where $ref points. */
    public static function canSee(Reference $ref): bool
    {
        if (self::isAdmin()) {
            return true;
        }

        return match ($ref->objectType) {
            // read_post maps a private post to read_private_posts and a draft
            // or pending one to edit_post — the same answer the post list gives.
            'post' => current_user_can('read_post', $ref->objectId),
            // A comment is shown to whoever may moderate it; a pending one is
            // otherwise invisible to everyone but its author.
            'comment' => current_user_can('edit_comment', $ref->objectId),
            'term' => self::canSeeTerm($ref->objectId),
            'user' => current_user_can('edit_user', $ref->objectId),
            'theme_mod' => current_user_can('edit_theme_options'),
            // Options, widgets and site settings are named only by their key,
            // and the key is the thing an administrator alone should read.
            default => false,
        };
    }

    /** Whether the meta key or option name beside a reference is printed. */
    public static function showsKeys(): bool
    {
        return self::isAdmin();
    }

    /**
     * The references this viewer may see, and how many were left out.
     *
     * @param Reference[] $refs
     * @return array{0: Reference[], 1: int}
     */
    public static function partition(array $refs): array
    {
        $visible = array_values(array_filter($refs, [self::class, 'canSee']));

        return [$visible, count($refs) - count($visible)];
    }

    /** The one line that stands for every withheld reference. Escaped HTML. */
    public static function withheldLine(int $count): string
    {
        if ($count < 1) {
            return '';
        }

        return '<p class="description">' . esc_html(sprintf(
            /* translators: %s: number of references the viewer is not allowed to see */
            _n(
                '%s reference is in a place your account can\'t open, so it isn\'t listed. An administrator sees it.',
                '%s references are in places your account can\'t open, so they aren\'t listed. An administrator sees them.',
                $count,
                'freshet-unused-media'
            ),
            number_format_i18n($count)
        )) . '</p>';
    }

    /**
     * Spend one fresh check from this viewer's budget. Administrators are not
     * budgeted. Not a lock: two requests in the same instant can both pass,
     * which costs one extra check and nothing else.
     */
    public static function spendFreshCheck(): bool
    {
        if (self::isAdmin()) {
            return true;
        }

        $name = self::BUDGET_TRANSIENT . get_current_user_id();
        $now = time();
        $budget = get_transient($name);

        if (!is_array($budget) || (int) ($budget['until'] ?? 0) <= $now) {
            $budget = ['used' => 0, 'until' => $now + self::CHECK_WINDOW];
        }

        if ((int) $budget['used'] >= self::CHECK_BUDGET) {
            return false;
        }

        $budget['used'] = (int) $budget['used'] + 1;
        set_transient($name, $budget, max(1, (int) $budget['until'] - $now));

        return true;
    }

    public static function budgetSpentMessage(): string
    {
        return __('You\'ve run a lot of usage checks in the last few minutes, so this one was skipped to keep the site responsive. The last result is still shown — try again in a few minutes.', 'freshet-unused-media');
    }

    private static function canSeeTerm(int $termId): bool
    {
        if (current_user_can('edit_term', $termId)) {
            return true;
        }

        $term = get_term($termId);

        return $term instanceof \WP_Term && is_taxonomy_viewable($term->taxonomy);
    }
}
