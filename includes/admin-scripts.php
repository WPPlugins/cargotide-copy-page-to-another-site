<?php
/**
 * Assets, loaded only on this plugin's own screen.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Bust the browser cache on an edit even without a version bump.
 *
 * @param string $rel Path relative to the plugin folder.
 * @return string
 */
function sitepack_asset_version($rel) {
    $f = SITEPACK_PATH . $rel;
    $m = is_readable($f) ? filemtime($f) : false;
    return false !== $m ? (string) $m : SITEPACK_VERSION;
}

/**
 * The strings the admin script needs, in one place so the settings screen and the push
 * screen cannot drift into two different wordings of the same prompt.
 *
 * @return array
 */
function sitepack_admin_js_data() {
    return [
        'ajax'  => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('sitepack_admin'),
        'i18n'  => [
            'confirmTitle'  => __('Are you sure?', 'cargotide-copy-page-to-another-site'),
            'confirm'       => __('Confirm', 'cargotide-copy-page-to-another-site'),
            'cancel'        => __('Cancel', 'cargotide-copy-page-to-another-site'),

            'applyTitle'    => __('Apply this package?', 'cargotide-copy-page-to-another-site'),
            'applyBody'     => __('Content and images in the package are written to this site. A rollback snapshot of everything about to be overwritten is taken first.', 'cargotide-copy-page-to-another-site'),
            'applyOk'       => __('Apply package', 'cargotide-copy-page-to-another-site'),

            'deleteTitle'   => __('Delete this package file?', 'cargotide-copy-page-to-another-site'),
            'deleteBody'    => __('The zip is removed from this site. Nothing that was already imported anywhere is affected.', 'cargotide-copy-page-to-another-site'),
            'deleteOk'      => __('Delete', 'cargotide-copy-page-to-another-site'),

            'revokeTitle'   => __('Revoke the pairing key?', 'cargotide-copy-page-to-another-site'),
            'revokeBody'    => __('Any site holding this key stops being able to push here immediately. You can generate a new one afterwards.', 'cargotide-copy-page-to-another-site'),
            'revokeOk'      => __('Revoke key', 'cargotide-copy-page-to-another-site'),

            'dropTitle'     => __('Remove this site?', 'cargotide-copy-page-to-another-site'),
            'dropBody'      => __('The saved address and its credential are deleted from this site. Nothing on the other site changes.', 'cargotide-copy-page-to-another-site'),
            'dropOk'        => __('Remove site', 'cargotide-copy-page-to-another-site'),

            'clearlogTitle' => __('Clear the activity log?', 'cargotide-copy-page-to-another-site'),
            'clearlogBody'  => __('This removes every entry listed here. Nothing that was built, pushed or imported is affected.', 'cargotide-copy-page-to-another-site'),
            'clearlogOk'    => __('Clear log', 'cargotide-copy-page-to-another-site'),

            'copied'        => __('Copied', 'cargotide-copy-page-to-another-site'),
            /* The clipboard API needs a secure context, and plenty of real wp-admins are
               plain HTTP, so this is a sentence people will actually see. */
            'copyFailed'    => __('Press Ctrl+C', 'cargotide-copy-page-to-another-site'),

            'nothingTitle'  => __('Nothing is ticked', 'cargotide-copy-page-to-another-site'),
            'nothingBody'   => __('Tick at least one item in the list first, then try again.', 'cargotide-copy-page-to-another-site'),
            'nothingOk'     => __('Got it', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * The admin screens that belong to CargoTide.
 *
 * Its own screen, and whatever an add-on adds. Two things read this list: what gets our
 * stylesheet and script, and what gets other plugins' notices stripped off it. They have to
 * be the same list, or an add-on's screen ends up either unstyled or carrying somebody
 * else's "leave us a review" banner directly under our title band.
 *
 * An add-on with a screen of its own still draws OUR cards, OUR buttons and OUR confirmation
 * dialog, so it needs the same kit; without this it would either ship a second copy that
 * drifts, or re-register the same handles and hope the order works out.
 *
 * @return string[] Admin page hook suffixes, which are also the screen ids.
 */
function sitepack_admin_screens() {
    /**
     * Filter the screens CargoTide treats as its own.
     *
     * @param string[] $hooks Admin page hook suffixes.
     */
    return (array) apply_filters('sitepack_admin_screens', ['tools_page_' . SITEPACK_PAGE]);
}

/**
 * @param string $hook Current admin page hook.
 */
function sitepack_enqueue_admin($hook) {
    if (!in_array($hook, sitepack_admin_screens(), true)) { return; }

    /* Brand webfonts. wp-admin does not load Outfit or Inter, so without this the screen
       silently falls back to the system font and stops matching the rest of the family.
       Self-hosted from assets/fonts/ rather than hot-linked, so the plugin still makes no
       external request at all. Enqueued FIRST, with the kit depending on it. */
    wp_enqueue_style(
        'shorezella-fonts',
        SITEPACK_URL . 'assets/css/shorezella-fonts.css',
        [],
        sitepack_asset_version('assets/css/shorezella-fonts.css')
    );
    wp_enqueue_style(
        'shorezella-admin',
        SITEPACK_URL . 'assets/css/shorezella-admin.css',
        ['shorezella-fonts'],
        sitepack_asset_version('assets/css/shorezella-admin.css')
    );
    wp_enqueue_style(
        'cargotide-settings',
        SITEPACK_URL . 'assets/css/settings.css',
        ['shorezella-admin'],
        sitepack_asset_version('assets/css/settings.css')
    );

    /* Dashicons for the promo panel and the confirmation modal's icon chip. */
    wp_enqueue_style('dashicons');

    wp_enqueue_script(
        'cargotide-admin',
        SITEPACK_URL . 'assets/js/admin-cargotide.js',
        [],
        sitepack_asset_version('assets/js/admin-cargotide.js'),
        true
    );
    wp_add_inline_script(
        'cargotide-admin',
        'window.cargotideAdmin = ' . wp_json_encode(sitepack_admin_js_data()) . ';',
        'before'
    );

    /* The push script is only useful on its own tab, and it carries the ajax nonce, so it is
       not loaded anywhere it cannot be used. It depends on the admin script for the shared
       confirmation modal. */
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the tab to decide what to enqueue.
    $tab = isset($_REQUEST['tab']) ? sanitize_key(wp_unslash($_REQUEST['tab'])) : 'export';
    if ('push' !== $tab) { return; }

    wp_enqueue_script(
        'cargotide-push',
        SITEPACK_URL . 'assets/js/admin-push.js',
        ['cargotide-admin'],
        sitepack_asset_version('assets/js/admin-push.js'),
        true
    );
    wp_add_inline_script(
        'cargotide-push',
        'window.cargotidePush = ' . wp_json_encode([
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sitepack_push'),
            'i18n'  => [
                'opening'      => __('Opening a transfer...', 'cargotide-copy-page-to-another-site'),
                /* translators: 1: site name, 2: package size. */
                'connected'    => __('Connected to %1$s. Sending %2$s.', 'cargotide-copy-page-to-another-site'),
                /* translators: 1: this chunk, 2: total chunks. */
                'sending'      => __('Sending part %1$d of %2$d...', 'cargotide-copy-page-to-another-site'),
                'planning'     => __('Uploaded. Asking the site what this would change...', 'cargotide-copy-page-to-another-site'),
                'uploaded'     => __('Nothing has changed on that site yet.', 'cargotide-copy-page-to-another-site'),
                'applying'     => __('Applying...', 'cargotide-copy-page-to-another-site'),
                'apply'        => __('Apply on the live site', 'cargotide-copy-page-to-another-site'),
                'discard'      => __('Discard this upload', 'cargotide-copy-page-to-another-site'),
                'confirmTitle' => __('Apply this package to the other site?', 'cargotide-copy-page-to-another-site'),
                'confirmBody'  => __('Content and images are written to the site you picked. A rollback snapshot is taken there first.', 'cargotide-copy-page-to-another-site'),
                'confirmOk'    => __('Apply it', 'cargotide-copy-page-to-another-site'),
                'cancelled'    => __('Push cancelled.', 'cargotide-copy-page-to-another-site'),
                'failed'       => __('The push failed.', 'cargotide-copy-page-to-another-site'),
                'badReply'     => __('The site answered with something that was not JSON. A security plugin or proxy may be in the way.', 'cargotide-copy-page-to-another-site'),
            ],
        ]) . ';',
        'before'
    );
}
add_action('admin_enqueue_scripts', 'sitepack_enqueue_admin');
