<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Scan;

use FreshetUnusedMedia\Detector\AttachedDetector;
use FreshetUnusedMedia\Detector\CommentDetector;
use FreshetUnusedMedia\Detector\DetectorInterface;
use FreshetUnusedMedia\Detector\FileClaimDetector;
use FreshetUnusedMedia\Detector\LikePatterns;
use FreshetUnusedMedia\Detector\OptionsDetector;
use FreshetUnusedMedia\Detector\PostContentDetector;
use FreshetUnusedMedia\Detector\PostmetaDetector;
use FreshetUnusedMedia\Detector\RecentUploadDetector;
use FreshetUnusedMedia\Detector\TermDescriptionDetector;
use FreshetUnusedMedia\Detector\TermMetaDetector;
use FreshetUnusedMedia\Detector\UserMetaDetector;

defined('ABSPATH') || exit;

/**
 * Runs all detectors against one attachment, computes the status
 * (any confirmed/possible reference = used) and persists the result.
 */
final class Scanner
{
    /**
     * The scan could not be completed, so the attachment has no verdict.
     *
     * Deliberately not a ResultStore status and never written to postmeta:
     * a failure is the absence of an answer, not a third kind of answer, and
     * the moment it became storable every listing, count, badge and filter
     * would have to learn a word for it. What is stored instead is nothing —
     * see scan().
     */
    public const STATUS_ERROR = 'error';

    /**
     * @param ScanState|null $state Where the reference index's completeness is
     *        recorded. Optional so every existing call site keeps working; a
     *        scan with no state given reads the same option a fresh one would.
     */
    public function __construct(
        private readonly ResultStore $store,
        private readonly ?ScanState $state = null,
    ) {
    }

    /**
     * Detector ids the reference index answers for — the eight broad table
     * passes, which is seven detectors because the comment detector reads two
     * tables.
     *
     * Anything not on this list runs its own `find()`, indexed library or not:
     * the three detectors that read no table (recent-upload, attached,
     * file-claim) ask about the attachment itself and cost nothing, and a
     * detector a site added through `freshet_unusedmedia_detectors` has nothing
     * in the index to read.
     */
    private const INDEXED = [
        'postmeta',
        'post-content',
        'options',
        'termmeta',
        'term-description',
        'usermeta',
        'comment',
    ];

    /**
     * Scan every row of one sibling group, sharing the broad passes across them.
     *
     * The delete path re-verifies by file: it expands one id into every row
     * standing on the same `_wp_attached_file` and scans all of them, and those
     * rows name the same file. Scanned one at a time, each of them re-issued the
     * detectors' whole-table `LIKE` pass for needles that were largely identical
     * — on a library where a file averages ten rows, the same expensive question
     * ten times over, and 94% of what a delete request spends (freshet-155).
     *
     * SharedReads is what makes it one pass. It is opened here and closed in the
     * `finally`, so the sharing lasts exactly as long as this group and a later
     * scan cannot read rows fetched for an earlier one. Nothing about a row's
     * verdict is shared: each row runs every detector against its own id and its
     * own basenames, so two rows of a group still reach different statuses —
     * which they must, because FileGroups::verdict() counts them individually.
     *
     * **The caller decides how much of the group it holds.** The delete path
     * holds all of it, because it is about to remove the file; the library scan
     * holds the rows of it inside the batch it is on, and the rest of the group
     * is scanned as its own group in the batch that reaches it
     * (FileGroups::groupsWithin(), freshet-161). Sharing part of a group is as
     * safe as sharing the whole of one — the union of a subset is narrower, and
     * every row still verifies against its own id and its own basenames — but it
     * is never *more* than a group: rows of two different files would widen the
     * pass with needles neither of them asked about.
     *
     * @param int[] $rowIds Attachment rows standing on one file — every one of
     *                      them, or the ones this caller holds.
     * @param bool  $useIndex Whether the reference index may answer for the
     *                        seven detectors it holds; see scan().
     * @return array<int, array{status: string, refs: Reference[], error?: string}>
     *         Keyed by row id, in the order given.
     */
    public function scanGroup(array $rowIds, bool $useIndex = true): array
    {
        SharedReads::open($rowIds);

        try {
            $results = [];

            foreach ($rowIds as $rowId) {
                $results[(int) $rowId] = $this->scan((int) $rowId, $useIndex);
            }

            return $results;
        } finally {
            SharedReads::close();

            // And the decoded value LikePatterns is holding, for the same
            // reason and at the same moment (freshet-366). On this path the
            // memo rarely earns anything — a live pass decodes a different row
            // each time — but what it must not do is leave a decoded blob
            // resident after the rows that wanted it are gone.
            LikePatterns::forgetDecoded();
        }
    }

    /**
     * Run every detector and record the verdict — unless one of them could not
     * read the database, in which case there is no verdict to record.
     *
     * **A scan that cannot answer refuses to answer** (freshet-141). A detector
     * whose query errored hands back the same empty array as one that genuinely
     * found nothing, and the difference between those two is the difference
     * between a file nobody uses and a file about to be deleted by mistake. So
     * QueryFailed is not caught and turned into "no references": it clears
     * whatever this attachment's stored result was and returns STATUS_ERROR.
     *
     * Clearing rather than keeping is the safe half. A stale `unused` left
     * behind would go on offering the file for deletion on the strength of a
     * scan that has since failed; with the meta gone the file reads as not yet
     * scanned, which puts it in neither list and in no delete batch.
     *
     * @param bool $useIndex Whether the reference index may answer for the seven
     *        detectors it holds. True — the default, and every scan path — reads
     *        the index on a library whose index is complete. False is the delete
     *        path: see the note above it.
     * @return array{status: string, refs: Reference[], error?: string}
     */
    public function scan(int $attachmentId, bool $useIndex = true): array
    {
        // A failure of ours has to still be there when we look for it, so the
        // slate is wiped once, here — never between two of this scan's own
        // reads. Without this, an error another plugin's query left on $wpdb
        // earlier in the request would fail every scan in it.
        Db::forget();

        $ctx = AttachmentContext::forAttachment($attachmentId);

        $detectors = [
            new PostmetaDetector(),
            new PostContentDetector(),
            new OptionsDetector(),
            new TermMetaDetector(),
            new TermDescriptionDetector(),
            new UserMetaDetector(),
            new CommentDetector(),
            new RecentUploadDetector(),
            new AttachedDetector(),
            new FileClaimDetector(),
        ];

        /** @var DetectorInterface[] $detectors */
        $detectors = apply_filters('freshet_unusedmedia_detectors', $detectors, $ctx);

        $refs = [];

        // Whether one pass over the corpus has already answered for the whole
        // library (freshet-290). **Complete, not merely present**: a half-built
        // index is a library most of whose rows have not been read, and
        // answering off one would read every unvisited file as unused. The
        // fallback below is the scan this plugin has always run — same
        // detectors, same verifiers — so an incomplete index costs time and
        // never an answer.
        //
        // **And whether this caller will accept that answer at all.** A scan
        // reads the index; a re-verification about to delete the file does not,
        // because a complete index is only as current as the pass that built it
        // and nothing dates a *finished* one (StaleIndex::isStale() answers
        // false once the cursor is gone, which is what finishing it does). A
        // library scanned a fortnight ago still reads `complete`, so seven of
        // the ten detectors would answer a deletion out of a fortnight-old
        // reading — and a post written since that names the file would be
        // invisible to the one check standing between a stale verdict and a
        // file that is gone (freshet-419). $useIndex is how that caller says so.
        //
        // **And whether the reading covers this file at all** (freshet-423).
        // The reading's id universe is the library as it stood when phase one
        // read it, and the file phase runs for hours after that on a large
        // library — so a file uploaded meanwhile is one the reading holds
        // nothing for, and seven of the ten detectors would read that silence
        // as "no references found". Those files are asked live, which is the
        // same fallback an incomplete index already takes; StaleIndex::covers()
        // carries the rest of it.
        $state = $this->state ?? new ScanState();
        $indexed = $useIndex
            && $state->indexIsComplete()
            && StaleIndex::covers($attachmentId, $state);

        // A scan that asks the site itself reads its galleries again too.
        if (!$indexed) {
            AttachedDetector::forget();
        }

        try {
            foreach ($detectors as $detector) {
                // The only measurement in the scan, and it is a subtraction
                // around a call that was going to happen anyway: nothing here
                // reads a clock per row, per query or per reference, and no
                // verdict, count or reference is computed from it. What it
                // buys is the run being able to say what it is doing and where
                // its time went (freshet-286). In the `finally` so a detector
                // that raises QueryFailed still reports the seconds it burned
                // before failing — the slowest check on a struggling database
                // is exactly the one worth seeing.
                $startedAt = microtime(true);
                $detectorId = $detector->id();

                try {
                    // The index holds the Reference this detector's own chain
                    // produced when the pass read the row — see ReferenceIndexer
                    // for why it is the same object either way, and why the
                    // evidence line therefore cannot move.
                    $found = $indexed && in_array($detectorId, self::INDEXED, true)
                        ? ReferenceIndex::references($attachmentId, $detectorId)
                        : $detector->find($ctx);

                    foreach ($found as $ref) {
                        $refs[] = $ref;
                    }
                } finally {
                    DetectorTiming::add($detectorId, microtime(true) - $startedAt);
                }
            }
        } catch (QueryFailed $e) {
            $this->store->clear($attachmentId);

            return ['status' => self::STATUS_ERROR, 'refs' => [], 'error' => $e->getMessage()];
        }

        $used = false;

        foreach ($refs as $ref) {
            if ($ref->countsAsUsed()) {
                $used = true;
                break;
            }
        }

        /** Final say on the computed status for site-specific edge cases. */
        $used = (bool) apply_filters('freshet_unusedmedia_is_used', $used, $refs, $ctx);

        $status = $used ? ResultStore::STATUS_USED : ResultStore::STATUS_UNUSED;

        $this->store->save($attachmentId, $status, $refs);

        return ['status' => $status, 'refs' => $refs];
    }
}
