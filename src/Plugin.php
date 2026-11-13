<?php

declare(strict_types=1);

namespace FreshetUnusedMedia;

use FreshetUnusedMedia\Admin\Ajax;
use FreshetUnusedMedia\Admin\AttachmentMetaBox;
use FreshetUnusedMedia\Admin\DeleteController;
use FreshetUnusedMedia\Admin\MediaColumn;
use FreshetUnusedMedia\Admin\OrphanExport;
use FreshetUnusedMedia\Admin\OwnScreenNotices;
use FreshetUnusedMedia\Admin\ToolsPage;
use FreshetUnusedMedia\Scan\ContentChanged;
use FreshetUnusedMedia\Scan\ResultStore;
use FreshetUnusedMedia\Scan\Scanner;
use FreshetUnusedMedia\Scan\ScanState;

defined('ABSPATH') || exit;

final class Plugin
{
    private static ?self $instance = null;

    private function __construct()
    {
        $store = new ResultStore();
        $scanner = new Scanner($store);
        $state = new ScanState();
        $deleter = new DeleteController($scanner, $store);
        $metaBox = new AttachmentMetaBox($store);

        if (is_admin()) {
            (new ToolsPage($store, $state))->hooks();
            (new MediaColumn($store))->hooks();
            (new OrphanExport())->hooks();
            $metaBox->hooks();
            (new Ajax($scanner, $store, $state, $deleter, $metaBox))->hooks();
            $deleter->hooks();
            // On our own screen, and only there, another plugin's admin
            // notices do not render (freshet-D337). It boots with the rest of
            // the admin screen above rather than from the optional bootstrap
            // below, because the screen that needs the quiet is part of this
            // plugin and is always here.
            (new OwnScreenNotices(ToolsPage::SLUG, FRESHET_UNUSEDMEDIA_VERSION))->hooks();
        }

        // Anything a build carries beyond the above boots from one class. A
        // build without it — this one, if the file is not there — has nothing
        // to boot: the autoloader answers nothing, this is one class_exists(),
        // and everything above is whole as it stands.
        if (class_exists(Extension\Bootstrap::class)) {
            Extension\Bootstrap::boot($store, $scanner, $state, $metaBox);
        }

        // Cheap staleness marker: any write to a table a detector reads may
        // change usage (freshet-437).
        (new ContentChanged())->hooks();
    }

    public static function boot(): self
    {
        return self::$instance ??= new self();
    }

    public static function instance(): self
    {
        return self::boot();
    }
}
