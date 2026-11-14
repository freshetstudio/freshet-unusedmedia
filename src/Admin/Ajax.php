<?php

declare(strict_types=1);

namespace FreshetUnusedMedia\Admin;

use FreshetUnusedMedia\Scan\Db;
use FreshetUnusedMedia\Scan\DeleteBudget;
use FreshetUnusedMedia\Scan\DetectorTiming;
use FreshetUnusedMedia\Scan\FileClaims;
use FreshetUnusedMedia\Scan\FileGroups;
use FreshetUnusedMedia\Scan\OrphanReferences;
use FreshetUnusedMedia\Scan\OrphanSizes;
use FreshetUnusedMedia\Scan\OrphanStore;
use FreshetUnusedMedia\Scan\QueryFailed;
use FreshetUnusedMedia\Scan\ReferenceIndex;
use FreshetUnusedMedia\Scan\ReferenceIndexer;
use FreshetUnusedMedia\Scan\ResultFilters;
use FreshetUnusedMedia\Scan\ResultStore;
use FreshetUnusedMedia\Scan\ScanProgress;
use FreshetUnusedMedia\Scan\Scanner;
use FreshetUnusedMedia\Scan\ScanState;
use FreshetUnusedMedia\Scan\ScanSuperseded;
use FreshetUnusedMedia\Scan\SizeSiblings;
use FreshetUnusedMedia\Scan\StaleIndex;

defined('ABSPATH') || exit;

/**
 * AJAX endpoints: single attachment check, full-scan batches, scan reset and
 * the delete-all-unused batches. Plus the no-JS fallback for the row action.
 */
final class Ajax
{
    public function __construct(
        private readonly Scanner $scanner,
        private readonly ResultStore $store,
        private readonly ScanState $state,
        private readonly DeleteController $deleter,
        private readonly AttachmentMetaBox $metaBox,
    ) {
    }

    public function hooks(): void
    {
        add_action('wp_ajax_freshet_unusedmedia_check', [$this, 'check']);
        add_action('wp_ajax_freshet_unusedmedia_scan_batch', [$this, 'scanBatch']);
        add_action('wp_ajax_freshet_unusedmedia_scan_reset', [$this, 'scanReset']);
        add_action('wp_ajax_freshet_unusedmedia_delete_batch', [$this, 'deleteBatch']);
        add_action('admin_post_freshet_unusedmedia_check_single', [$this, 'checkSingleFallback']);
    }

    /**
     * Single on-demand check (row action, meta box rescan).
     *
     * **`useIndex: false`, for the same reason the delete path refuses it**
     * (freshet-421, after freshet-419). This is the button the documentation
     * points people at when they want to confirm one file before deleting it,
     * and the word on it is "Check usage" — a promise about the site now, not
     * about the pass that read it. Nothing dates a *finished* reference index
     * (StaleIndex::isStale() answers false once the cursor is gone, which is
     * what finishing leaves behind), so a library scanned a fortnight ago still
     * reads `complete` and seven of the ten detectors would answer this click
     * out of that fortnight-old reading. An image put on a page yesterday would
     * read "Unused" today, under a button that had just been pressed to ask.
     *
     * The cost is the broad passes for one attachment, which is what this
     * endpoint cost on every library before there was an index at all, and it
     * happens because someone asked for it. The library scan keeps the index —
     * see scanBatch() — because one pass over the corpus is what it bought.
     */
    public function check(): void
    {
        check_ajax_referer('freshet_unusedmedia_ajax');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(['message' => __('Not allowed.', 'freshet-unused-media')], 403);
        }

        $id = absint($_POST['id'] ?? 0);

        if ($id === 0 || get_post_type($id) !== 'attachment') {
            wp_send_json_error(['message' => __('Unknown attachment.', 'freshet-unused-media')], 400);
        }

        // Anyone who can upload may ask, so a non-administrator's fresh checks
        // come out of a per-user budget (freshet-488) — the reply below is
        // filtered to what they may read, but the scan itself costs the same.
        if (!EvidenceAccess::spendFreshCheck()) {
            wp_send_json_error(['message' => EvidenceAccess::budgetSpentMessage()], 429);
        }

        $result = $this->scanner->scan($id, useIndex: false);

        // A check that could not read the database has not found this file
        // unused — it has found nothing. Answering with a verdict-shaped reply
        // would put a badge on the row that no scan stands behind (freshet-141).
        if ($result['status'] === Scanner::STATUS_ERROR) {
            wp_send_json_error(['message' => QueryFailed::userMessage()], 500);
        }

        // The scan decides this row; the badge reports its file. Rendering what
        // the scan just returned would put "Unused" back on a row whose file a
        // sibling keeps, one click after the column stopped saying it.
        wp_send_json_success([
            'status' => $result['status'],
            'badge' => StatusBadge::forRow($id, $this->store),
            'evidence' => $this->metaBox->renderEvidence($id),
        ]);
    }

    /**
     * No-JS fallback for the media row action: scan, then bounce back.
     *
     * It is the same button as check() for someone with JavaScript off, so it
     * asks the site rather than the index for the same reason — see the note
     * above check(). The two must not disagree about how current the answer is.
     */
    public function checkSingleFallback(): void
    {
        if (!current_user_can('upload_files')) {
            wp_die(esc_html__('Not allowed.', 'freshet-unused-media'));
        }

        check_admin_referer('freshet_unusedmedia_check_single');

        $id = absint($_GET['attachment'] ?? 0);

        if ($id !== 0 && get_post_type($id) === 'attachment') {
            // The same budget as check(): the two buttons are one button.
            if (!EvidenceAccess::spendFreshCheck()) {
                wp_die(esc_html(EvidenceAccess::budgetSpentMessage()), '', ['response' => 429, 'back_link' => true]);
            }

            $this->scanner->scan($id, useIndex: false);
        }

        wp_safe_redirect(wp_get_referer() ?: admin_url('upload.php'));
        exit;
    }

    /** One batch of the full-library scan. */
    public function scanBatch(): void
    {
        check_ajax_referer('freshet_unusedmedia_manage');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Not allowed.', 'freshet-unused-media')], 403);
        }

        global $wpdb;

        $state = $this->state->current();

        // What a resume stands on, asked before it is resumed. A scan is a
        // reading of the site taken at a moment, and this one may have been
        // taken a fortnight ago with the tab left open — in which case
        // finishing it would list files as unused on evidence that old
        // (freshet-413). The reading is taken again instead and the verdicts
        // standing on it go with it; `$state` is left null so the block below
        // sizes and starts the fresh scan exactly as it does for a scan
        // somebody asked for.
        $staleFrom = 0;

        if ($state !== null && StaleIndex::isStale($this->state)) {
            $staleFrom = StaleIndex::rebuild($this->state, $this->store);
            $state = null;
        }

        // Both of these are guarded for the same reason the detectors are: a
        // failed count sizes the scan at zero and a failed cursor query comes
        // back as an empty batch, which this method reads as "finished". A
        // scan that stops early and calls itself complete is the quiet short
        // answer freshet-141 is about, one level above the detectors.
        try {
            if ($state === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simple count to size the scan.
                $total = (int) Db::value('library size', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'"));

                // A fresh scan describes the library as it is now, so last time's
                // orphaned sizes go with the old results rather than outliving them.
                OrphanSizes::reset();

                // And so does the reference index: it is a reading of the site's
                // content at a moment, and this scan is a reading of now
                // (freshet-290).
                //
                // **Before the run starts, not after it.** resetIndex() dates
                // the discard, finish() compares that date against the run's
                // `started_at` to decide whether this run is entitled to
                // release the verdicts it is holding back (freshet-422), and a
                // mark dated one second *after* the run it belongs to would
                // hold the whole library back for ever. Two statements whose
                // order carries a meaning, so they are in the order that means
                // what is true: the reading went, and then this run began.
                $this->state->resetIndex();

                $state = $this->state->start($total, $staleFrom);
            }

            // Phase one, and it comes before the first attachment is asked
            // about: read the site's content once and record which attachments
            // every entry names, so the loop below answers each file from that
            // reading rather than putting the whole corpus to it
            // (_unusedmedia-1-1.md §2). It is batched like everything else here
            // — a host's max_execution_time can be ten seconds — and the browser
            // is told which phase it is watching, because the two phases are
            // measured in different units.
            //
            // **The bar runs off this phase's own pair while this phase runs**:
            // corpus rows read against corpus rows there are, counted once when
            // the pass started (freshet-390). It used to be sent `done` — the
            // file count, which is zero for the whole of phase one — so the bar
            // sat at nothing for the forty minutes a large library spends here
            // while the line underneath counted up. One bar, two sets of
            // figures, and the label says which set.
            if (!$this->state->indexIsComplete()) {
                $progress = (new ReferenceIndexer($this->state))->advance($this->batchBudget());

                if (!$progress['complete']) {
                    $total = max($state['total'], $state['done']);

                    wp_send_json_success([
                        'finished' => false,
                        'done' => $state['done'],
                        'total' => $total,
                        'percent' => ScanProgress::percent($progress['total_rows'], $progress['corpus_rows']),
                        'errors' => $state['errors'],
                        'label' => $this->rebuiltStatement($staleFrom)
                            . ScanProgress::indexLabel($progress['total_rows'], $progress['total_entries'], $progress['corpus_rows']),
                        'resume' => ScanProgress::resumeLabel($state['done'], $total),
                    ]);
                }
            }

            $batchSize = max(1, (int) apply_filters('freshet_unusedmedia_batch_size', 10));

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ID-ascending cursor batch; picks up mid-scan uploads.
            $ids = array_map('intval', Db::rows('scan batch', $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d",
                $state['cursor'],
                $batchSize
            ))));
        } catch (ScanSuperseded) {
            // Somebody else is building the index and this request has been
            // writing into their pass. Nothing is wrong with the scan that is
            // still running — it is the one with the answers — so this is a
            // 409 and a sentence, and the loop in the browser stops on it
            // (freshet-424; the JS surfaces the body of any refusal).
            wp_send_json_error(['message' => ScanSuperseded::userMessage()], 409);
        } catch (QueryFailed) {
            wp_send_json_error(['message' => QueryFailed::userMessage()], 500);
        }

        if ($ids === []) {
            try {
                // The file pass is over, so every size with no original has
                // been found, and one pass over the content now says which of
                // them a page still names (OrphanReferences). Its own replies
                // until it is done, like phase one: on a large library it may
                // not fit one request, and the run is not finished until it is.
                if (!OrphanReferences::advance($this->batchBudget())) {
                    $orphans = OrphanStore::summary();
                    $checked = $orphans['count'] - $orphans['unchecked'];

                    wp_send_json_success([
                        'finished' => false,
                        'done' => $state['done'],
                        'total' => $state['total'],
                        'percent' => ScanProgress::percent($checked, $orphans['count']),
                        'errors' => $state['errors'],
                        'label' => sprintf(
                            /* translators: 1: number of size files checked so far, 2: number of size files in total */
                            __('Checking sizes with no original against post content: %1$s of %2$s.', 'freshet-unused-media'),
                            number_format_i18n($checked),
                            number_format_i18n($orphans['count'])
                        ),
                        'resume' => ScanProgress::resumeLabel($state['done'], $state['total']),
                    ]);
                }

                $unused = $this->store->counts()['unused'];
            } catch (QueryFailed) {
                // The scan itself did finish — the cursor read past the end of
                // the library — but the tally it would be reported with did not
                // run. Marking it finished on a zero nobody counted is what
                // freshet-152 is about, so the state is left running and the
                // browser is told to ask again.
                wp_send_json_error(['message' => QueryFailed::userMessage()], 500);
            }

            $this->state->finish($unused);

            wp_send_json_success([
                'finished' => true,
                'done' => $state['done'],
                'total' => $state['total'],
                'percent' => ScanProgress::percent($state['done'], $state['total']),
                'unused' => $unused,
                'errors' => $state['errors'],
            ]);
        }

        // What this batch costs, from the first query it issues. Its own clock
        // rather than the budget's below: the budget is a ceiling on the
        // scanning loop, while this is what the batch spent altogether, and an
        // estimate built on the smaller of the two would always run fast
        // (freshet-286).
        $batchStarted = microtime(true);

        // One query for the whole batch's sibling groups instead of one per
        // file: FileClaimDetector asks for them, and an unprimed lookup scans
        // every attached-file row in the library.
        FileGroups::prime($ids);

        // And one query for the whole batch's index rows, where a complete index
        // is what the scan is reading. Same shape and the same lifetime as the
        // line above: dropped with the other per-batch structures below.
        ReferenceIndex::prime($ids);

        // Time-box the batch: a request that hits max_execution_time never
        // advances the cursor, and the scan would retry the same IDs forever.
        // Stopping early keeps every batch making progress on large libraries.
        $budget = $this->batchBudget();
        $started = microtime(true);
        $processed = 0;
        $errors = 0;
        $last = $state['cursor'];

        // The batch's own sibling groups, so the detectors' whole-table passes
        // are issued once per file in it rather than once per row standing on
        // that file (freshet-161). Each row still gets its own verdict.
        $scanned = [];

        // Nothing else in this request scans, so the tally below belongs to
        // this batch alone — cleared first all the same, because anything
        // hooked into the admin could have run a scan of its own before it.
        DetectorTiming::flush();

        foreach (FileGroups::groupsWithin($ids) as $group) {
            foreach ($this->scanner->scanGroup($group) as $rowId => $result) {
                $scanned[$rowId] = $result['status'];
                OrphanSizes::observeAttachment($rowId);
            }

            // The budget is spent between groups rather than between rows, which
            // is what makes a group's shared reads worth issuing at all: cutting
            // one in half would leave its remaining rows to ask the whole
            // question again next time. A group is a subset of the batch, so the
            // overrun is still bounded by one batch's work.
            if (microtime(true) - $started > $budget) {
                break;
            }
        }

        // The cursor advances over the rows this batch scanned *without a gap*.
        // A group can hold a row from further down the batch, so what a
        // cut-short batch scanned is not always a leading run of it — and a
        // cursor written past a row nobody scanned is a row skipped for the
        // whole run. Rows scanned past the gap keep their verdicts and are
        // simply scanned again in the next batch, which is also what stops
        // `done` counting them twice.
        foreach ($ids as $id) {
            if (!isset($scanned[$id])) {
                break;
            }

            if ($scanned[$id] === Scanner::STATUS_ERROR) {
                // Counted, and the cursor still advances: the attachment now
                // has no stored status at all, so it reads as unscanned and is
                // in neither list. The figure is what makes the run say so.
                ++$errors;
            }

            ++$processed;
            $last = $id;
        }

        // Nothing that was read from disk survives the batch: the directory
        // listing is the one structure here that grows with the library rather
        // than with the batch, and a request that keeps it has kept the wrong
        // thing (freshet-124).
        SizeSiblings::flush();
        OrphanSizes::flush();
        FileClaims::flush();
        ReferenceIndex::flush();

        // What this batch spent, and on what. Seconds of scanning rather than
        // seconds on the wall: the gap between two batches is a person reading
        // the screen, and an estimate that counted it would be an estimate of
        // how long they read for (freshet-286).
        $batchTiming = DetectorTiming::take();
        $state = $this->state->advance($last, $processed, $errors, SizeSiblings::takeDirectoryReads(), microtime(true) - $batchStarted, $batchTiming);

        $total = max($state['total'], $state['done']);

        // The sentence arrives finished. The browser has neither the site's
        // number formatting nor its translations, and this line carries both —
        // see ScanProgress.
        $label = $this->rebuiltStatement($staleFrom)
            . ScanProgress::label($state['done'], $total, $state['elapsed'], $batchTiming);

        if ($state['errors'] > 0) {
            // A run that lost answers says so while it is still running, not
            // only in the notice after the reload: the count is the difference
            // between "nothing references these files" and "nobody asked".
            $label .= ' ' . sprintf(
                /* translators: %s: number of files the database would not answer for */
                _n(
                    '%s file could not be checked — the database returned an error.',
                    '%s files could not be checked — the database returned an error.',
                    $state['errors'],
                    'freshet-unused-media'
                ),
                number_format_i18n($state['errors'])
            );
        }

        wp_send_json_success([
            'finished' => false,
            'done' => $state['done'],
            'total' => $total,
            // The file phase's own pair. Sent composed, like the line and the
            // Resume count, because which pair the bar is drawn from is a thing
            // only this side knows — see the phase-one reply above.
            'percent' => ScanProgress::percent($state['done'], $total),
            'errors' => $state['errors'],
            'label' => $label,
            // What the Resume button will say once this batch is the last one.
            // The page printed that button's count at load and nothing in the
            // browser could recompute it, so a scan stopped at 170 kept
            // offering to resume from 130 until a reload (freshet-304). It
            // rides every reply rather than a stop-only one: the stop is a flag
            // the browser sets, the server is never told, and the count that
            // matters is the one the last completed batch earned.
            'resume' => ScanProgress::resumeLabel($state['done'], $total),
        ]);
    }

    public function scanReset(): void
    {
        check_ajax_referer('freshet_unusedmedia_manage');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Not allowed.', 'freshet-unused-media')], 403);
        }

        $this->state->reset();

        // The content reading goes with the cursor. Leaving a complete index
        // behind would mean the next scan answered every file from a reading of
        // the site taken before whatever the person reset the scan to re-check
        // (freshet-290).
        //
        // **The verdicts stay, and are dated instead** (freshet-415). They are
        // post meta on every attachment in the library, so this is the one
        // question Reset cannot settle in a request anyway — and the person who
        // pressed it may still be reading the list it produced. What resetIndex()
        // records on its way out is *when* the reading went, which is what
        // closes the delete offer on every verdict older than that until the
        // new scan reaches its file. Nothing is destroyed to achieve it, which
        // is the half of this StaleIndex::rebuild() has no use for: there the
        // plugin decided, not the person, and the verdicts go.
        $this->state->resetIndex();

        wp_send_json_success();
    }

    /**
     * The statement a rebuilt scan's first reply carries, ready to sit in front
     * of whichever progress line that reply would have sent — and '' for every
     * other reply, which is all of them but one.
     *
     * It rides the progress line because that is the only thing the person is
     * looking at: pressing Resume reloads nothing, so a screen-rendered notice
     * would not be read until the scan finishes, which is hours on the
     * libraries this matters on. The same sentence is also rendered by
     * ToolsPage for anyone who opens the page while this scan is still running
     * — one composer, two surfaces (StaleIndex::statement()).
     */
    private function rebuiltStatement(int $staleFrom): string
    {
        return $staleFrom !== 0 ? StaleIndex::statement($staleFrom) . ' ' : '';
    }

    /**
     * How long one request may spend scanning.
     *
     * Hoisted out of scanBatch() because the index pass above it needs the same
     * ceiling for the same reason — a request that runs past
     * max_execution_time advances no cursor, and the phase then repeats its own
     * work for ever.
     */
    private function batchBudget(): float
    {
        $limit = (int) ini_get('max_execution_time');

        return (float) apply_filters('freshet_unusedmedia_batch_seconds', $limit > 0 ? min(20, $limit / 2) : 20);
    }

    /**
     * One batch of delete-all-unused: each ID is re-verified before deletion.
     *
     * The screen's filter travels with every batch. It has to: the button the
     * user pressed named a filtered subset and a count to go with it, so a loop
     * that walked the whole unused set would delete files that count never
     * covered. `after` is the cursor the store hands back — see unusedIds().
     *
     * The batch is a ceiling and not a promise. What a request actually gets
     * through is decided by DeleteBudget, because five files is a different
     * amount of work on a library where a file averages ten attachment rows;
     * a batch that stops early is a shorter batch, and the loop comes back for
     * what it left.
     */
    public function deleteBatch(): void
    {
        check_ajax_referer('freshet_unusedmedia_manage');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Not allowed.', 'freshet-unused-media')], 403);
        }

        $filters = ResultFilters::fromRequest(wp_unslash($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above; every value is validated in fromRequest().
        $after = absint($_POST['after'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.

        try {
            $batch = $this->store->unusedIds(5, $filters, $after);
        } catch (QueryFailed) {
            // An empty batch is how this loop is told it has finished. A read
            // that did not answer must not be allowed to say that.
            wp_send_json_error(['message' => QueryFailed::userMessage()], 500);
        }

        if ($batch['ids'] === []) {
            wp_send_json_success(array_merge(
                ['finished' => true, 'deleted' => 0, 'skipped' => 0, 'failed' => 0, 'left_on_disk' => 0, 'remaining' => 0, 'cursor' => 0],
                $this->unusedFigure()
            ));
        }

        $result = $this->deleter->deleteVerified($batch['ids'], DeleteBudget::forRequest());

        $cursor = $batch['cursor'];

        // A batch that ran out of time hands its untouched files to the next
        // request, and the cursor must not step over them. Only when one is in
        // play: without a size filter the cursor is 0 and unusedIds() does not
        // read it, because the files are still in the unused pool and its own
        // query finds them again. Winding an unused cursor forward there would
        // invent a position the next batch would then be bound by.
        if ($cursor > 0 && $result['remaining'] !== []) {
            $cursor = max(0, $result['remaining'][0] - 1);
        }

        wp_send_json_success(array_merge([
            // Never `true` on a short batch: `finished` is what stops the loop
            // and reports a completed pass, and a run cut short has not made
            // one (freshet-141).
            'finished' => false,
            'deleted' => $result['deleted'],
            'skipped' => $result['skipped'],
            'failed' => $result['failed'],
            'left_on_disk' => $result['left_on_disk'],
            'remaining' => count($result['remaining']),
            'cursor' => $cursor,
        ], $this->unusedFigure()));
    }

    /**
     * How many files are unused *now*, on every delete reply.
     *
     * A batch loop never reloads the page, so a reply that says only what it
     * removed leaves the figure on screen saying what it said before the first
     * click — the screen has no other way to learn the number moved. Sending it
     * back is what makes it move without a second round trip to fetch it.
     *
     * Nothing is remembered between requests, and nothing may be: counts() is a
     * live aggregate over the grouped subquery, and the whole point is that this
     * answer is different every time it is asked. It counts *files*, because
     * counts() does — the same unit the listing and the delete loop work in.
     *
     * The formatted twin travels with the integer because the DOM needs the
     * number in the site's locale and number_format_i18n() has no JS half.
     *
     * A count that did not run sends neither key rather than a zero (freshet-152).
     * The reply is about a deletion that did happen and must still be delivered
     * — what it removed is not in doubt — so this is the one caller that
     * degrades instead of refusing. Absent, updateCount() in admin.js returns
     * without touching the DOM, so the heading keeps the last number a database
     * actually produced rather than being rewritten to one it did not.
     *
     * @return array{unused?: int, unused_display?: string}
     */
    private function unusedFigure(): array
    {
        try {
            $unused = $this->store->counts()['unused'];
        } catch (QueryFailed) {
            return [];
        }

        return ['unused' => $unused, 'unused_display' => number_format_i18n($unused)];
    }
}
