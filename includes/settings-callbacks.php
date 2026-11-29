<?php
/**
 * Shared pieces of the admin screen: the capability, the tab list, the small field
 * components, the upgrade panel, and the screen hygiene every tab depends on.
 *
 * These are here rather than in settings-page.php because the Push tab draws the same
 * tooltips and toggles, and a component written twice is a component that drifts.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * The capability required to use this screen.
 *
 * Filterable so an add-on can let a non-administrator role in without the site having to
 * hand out `manage_options`. The default is unchanged, so nothing about the free plugin
 * behaves differently on its own.
 *
 * @return string
 */
function sitepack_admin_cap() {
    return (string) apply_filters('sitepack_admin_cap', 'manage_options');
}

/**
 * The tabs on this screen, as slug => label.
 *
 * One filterable list that the nav bar, the tab whitelist and the router all read, so a tab
 * added by an add-on is reachable rather than rendering a nav item that goes nowhere.
 *
 * @return array<string,string>
 */
/**
 * The capability needed to CHANGE this site's settings, as opposed to using the tool.
 *
 * The same as sitepack_admin_cap() unless something says otherwise, so nothing changes on a
 * site with no add-on. It exists because an add-on that delegates pushing to an editor has to
 * lower sitepack_admin_cap() for that person, and the settings tab decides what this site
 * accepts from other sites. Lowering one must not lower the other.
 *
 * @return string
 */
function sitepack_settings_cap() {
    /**
     * Filter the capability required to change CargoTide's settings.
     *
     * @param string $cap Capability name.
     */
    return (string) apply_filters('sitepack_settings_cap', sitepack_admin_cap());
}

function sitepack_tabs() {
    $tabs = [
        'export'   => __('Export from this site', 'cargotide-copy-page-to-another-site'),
        'push'     => __('Push to a site', 'cargotide-copy-page-to-another-site'),
        'import'   => __('Import a package', 'cargotide-copy-page-to-another-site'),
        'settings' => __('Settings', 'cargotide-copy-page-to-another-site'),
        'activity' => __('Activity', 'cargotide-copy-page-to-another-site'),
        'plugins'  => __('Our plugins', 'cargotide-copy-page-to-another-site'),
    ];

    /**
     * Filter the tabs on the CargoTide screen.
     *
     * An add-on adding a tab must also render it, by hooking `sitepack_render_tab_<slug>`.
     *
     * @param array<string,string> $tabs Slug => label.
     */
    return (array) apply_filters('sitepack_screen_tabs', $tabs);
}

/**
 * The "?" help marker. Goes at the START of the <td>, before the control it explains.
 *
 * Per-field help belongs in the bubble rather than in a paragraph under the field: a column
 * of explanatory prose makes a settings screen twice as tall and half as readable.
 *
 * Pass $top for a control that is more than one line tall (a textarea, a radio fieldset, a
 * grid of checkboxes). The marker then sits level with the FIRST line of that control rather
 * than halfway down it, which is what the default vertical-align:middle would do.
 *
 * @param string $text Help text, already translated.
 * @param bool   $top  Align the marker to the top of a tall control.
 */
function sitepack_tip($text, $top = false, $after = false) {
    echo sitepack_tip_html($text, $top, $after);   // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
}

/**
 * The same marker, RETURNED rather than printed.
 *
 * Use this one anywhere the tip is an argument to printf() or sprintf(). PHP evaluates a
 * call's arguments before the call itself runs, so a helper that echoes prints its output
 * BEFORE the printf that was supposed to place it: the marker lands against whatever control
 * came last, and the final one in a block is orphaned on a line of its own explaining
 * nothing. Both happened on the Automation tab. A tip that is a statement can keep using
 * sitepack_tip(); a tip that fills a placeholder has to be this.
 *
 * @param string|string[] $text Help text, already translated. An array renders one
 *                              paragraph per entry.
 * @param bool   $top   Align the marker to the top of a tall control.
 * @param bool   $after The marker FOLLOWS what it explains instead of leading it, which is
 *                      what a checkbox row needs: the label is the control, so there is no
 *                      start-of-cell to lead. Moves the kit's 20px gap to the other side.
 * @return string
 */
function sitepack_tip_html($text, $top = false, $after = false) {
    $class = ($top ? ' is-top' : '') . ($after ? ' is-after' : '');

    /* An ARRAY of paragraphs, or a single string for a one-line tip.
       An array rather than one string with blank lines in it: a translator gets three short
       sentences instead of one wall with newlines buried in it, and the source stays readable.
       Help text long enough to actually explain a setting reads as a run-on without the
       breaks, however good each sentence is on its own. */
    $paras = [];
    foreach ((array) $text as $para) {
        $para = trim(preg_replace('/\s+/', ' ', (string) $para));
        if ('' !== $para) { $paras[] = $para; }
    }
    if (!$paras) { return ''; }

    /* Blocks are spans, not <p>. This sits inside a <span> inside a <span>, and a <p> is flow
       content while a span may only hold phrasing content, so <p> here is invalid markup. */
    $body = '';
    foreach ($paras as $para) {
        $body .= '<span class="shorezella-tipp">' . esc_html($para) . '</span>';
    }

    /* An attribute cannot hold markup, so the label is the same words on one line. That is
       what a screen reader wants in any case: it announces the label as a single string. */
    return sprintf(
        '<span class="shorezella-tooltip%2$s" tabindex="0" role="img" aria-label="%1$s">?'
        . '<span class="shorezella-tooltiptext">%3$s</span></span>',
        esc_attr(implode(' ', $paras)),
        $class,
        $body   // built escaped, paragraph by paragraph
    );
}

/**
 * A brand toggle switch bound to a checkbox field.
 *
 * @param string $name    Field name.
 * @param bool   $checked Current state.
 * @param string $label   Optional text shown beside the switch.
 */
function sitepack_toggle_field($name, $checked, $label = '') {
    echo '<span class="cargotide-switch">';
    printf(
        '<label class="shorezella-toggle"><input type="checkbox" name="%1$s" value="1"%2$s><span class="shorezella-slider"></span></label>',
        esc_attr($name),
        checked((bool) $checked, true, false)
    );
    if ('' !== $label) {
        printf('<span class="cargotide-switch-text">%s</span>', esc_html($label));
    }
    echo '</span>';
}

/**
 * A radio group, one choice per line, each with a sentence under it.
 *
 * Core's own `.description` rather than a class of our own: the brand kit already inherits
 * core's settings typography on these screens, and a second grey-small-text class that has to
 * be kept in step with it is a liability for one field.
 *
 * @param string $name    Field name.
 * @param string $value   The choice currently stored.
 * @param array  $choices key => ['label' => string, 'note' => string].
 */
function sitepack_radio_field($name, $value, $choices) {
    echo '<fieldset class="cargotide-choices">';
    foreach ($choices as $key => $choice) {
        printf(
            '<label><input type="radio" name="%1$s" value="%2$s"%3$s> %4$s</label>',
            esc_attr($name),
            esc_attr($key),
            checked((string) $value, (string) $key, false),
            esc_html($choice['label'])
        );
        if (!empty($choice['note'])) {
            printf('<p class="description">%s</p>', esc_html($choice['note']));
        }
    }
    echo '</fieldset>';
}

/**
 * An empty state. Zella is allowed here: it is friendly microcopy, not a transaction.
 *
 * @param string $text Sentence explaining what to do next.
 */
function sitepack_empty_state($text) {
    printf('<p class="cargotide-empty">%s</p>', esc_html($text));
}

/**
 * @param string $kind    info|success|warning|error.
 * @param string $message Already translated message.
 */
/**
 * Queue a message about something the operator just DID, for the top of the screen.
 *
 * This is the AltTide placement: directly under the tab strip, outside every card, and
 * dismissible. A result belongs to the screen, not to whichever section happens to be
 * drawn first, and "Settings saved." wedged between a heading band and the paragraph
 * explaining that section reads as part of the section.
 *
 * Queued rather than printed because the tabs handle their own POSTs: by the time a tab
 * knows it saved something, the top of the page is long gone. sitepack_screen_notices()
 * prints the queue in front of the buffered tab output.
 *
 * @param string $kind    info|success|warning|error.
 * @param string $message Already translated.
 */
function sitepack_add_notice($kind, $message) {
    $queue =& sitepack_notice_queue();
    $queue[] = [$kind, $message];
}

/**
 * The queue itself, by reference so callers can append to it.
 *
 * @return array
 */
function &sitepack_notice_queue() {
    static $queue = [];
    return $queue;
}

/**
 * Print everything queued, then empty it.
 *
 * `inline` keeps WordPress from relocating it, and `is-dismissible` gets the close button
 * from core's own admin script, which is the same pair AltTide uses.
 */
function sitepack_screen_notices() {
    $queue =& sitepack_notice_queue();
    foreach ($queue as $item) {
        /* <strong> because that is what core's settings_errors() prints, and AltTide gets
           it for free by calling core. Without it the same message reads bold in one of our
           plugins and regular in the other. */
        printf(
            '<div class="notice notice-%s is-dismissible inline"><p><strong>%s</strong></p></div>',
            esc_attr($item[0]),
            esc_html($item[1])
        );
    }
    $queue = [];
}

/**
 * An INLINE message, printed where it stands.
 *
 * For something true about the section it sits in ("you may push but not configure"), not
 * for the result of an action. Results go to sitepack_add_notice().
 *
 * @param string $kind    info|success|warning|error.
 * @param string $message Already translated.
 */
function sitepack_notice($kind, $message) {
    printf(
        '<div class="notice notice-%s inline"><p>%s</p></div>',
        esc_attr($kind),
        esc_html($message)
    );
}

/**
 * Keep this screen clean.
 *
 * WordPress dumps every plugin's admin_notices at the top of every admin page, so foreign
 * "leave us a review" banners land directly under the title band and read as ours. Drop them
 * on our own screens only, which is the same list the assets load on. This is safe because
 * every message this plugin shows is inline markup in the page body, never the admin_notices
 * hook. Keep it that way.
 */
function sitepack_clear_foreign_notices() {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && in_array($screen->id, sitepack_admin_screens(), true)) {
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
    }
}
add_action('in_admin_header', 'sitepack_clear_foreign_notices', 1000);

/* ---------------------------------------------------------------- readiness */

/**
 * The state of the two ends, as a list of facts.
 *
 * This exists because of the one thing this plugin cannot assume you know: CargoTide has TWO
 * ends. Being set up is split across two tabs (the sites you can send to live on Push, and
 * whether this site accepts content lives on Settings) and one fact that was written down
 * nowhere, which is that the far site needs the plugin as well. Somebody who installs it on a
 * single site and then wonders why nothing works is the likeliest support ticket this plugin
 * has, and no tab they had a reason to open would have told them.
 *
 * It is a STATUS LINE, not a checklist, and that distinction decides the wording. "Receiving:
 * off" is the correct and permanent setting for a laptop that only ever pushes out, so it is
 * stated plainly and never painted as an error. Only a fact with something to do about it
 * carries a link, and only a link the current user is actually allowed to follow.
 *
 * @return array<string,array{label:string,value:string,ok:bool,url:string,do:string}>
 */
function sitepack_readiness_items() {
    $count   = count(sitepack_connections());
    $receive = (bool) sitepack_get_option('sitepack_receive_enabled');
    $may_set = current_user_can(sitepack_settings_cap());

    $items = [
        'sending'   => [
            'label' => __('Sending', 'cargotide-copy-page-to-another-site'),
            'value' => $count
                ? sprintf(
                    /* translators: %d: how many sites have been saved. */
                    _n('%d site saved', '%d sites saved', $count, 'cargotide-copy-page-to-another-site'),
                    $count
                )
                : __('no site saved yet', 'cargotide-copy-page-to-another-site'),
            'ok'    => ($count > 0),
            'url'   => sitepack_url(['tab' => 'push']),
            'do'    => __('Add a site', 'cargotide-copy-page-to-another-site'),
        ],
        'receiving' => [
            'label' => __('Receiving', 'cargotide-copy-page-to-another-site'),
            'value' => $receive
                ? __('on, this site accepts pushes', 'cargotide-copy-page-to-another-site')
                : __('off, nothing can push here', 'cargotide-copy-page-to-another-site'),
            'ok'    => $receive,
            /* A delegate can push but cannot change what this site accepts, so they are told
               the state and not offered a link into a screen that would refuse them. */
            'url'   => $may_set ? sitepack_url(['tab' => 'settings']) : '',
            'do'    => __('Turn it on', 'cargotide-copy-page-to-another-site'),
        ],
    ];

    /**
     * Filter the facts shown in the readiness line under the tabs.
     *
     * @param array<string,array> $items Key => label, value, ok, url, do.
     */
    return (array) apply_filters('sitepack_readiness_items', $items);
}

/**
 * Draw the readiness line.
 *
 * Under the tabs, on every tab, because a status line that is only on some screens is worse
 * than none: you cannot trust what its absence means. One row, so it costs a returning user
 * nothing. The sentence about the far site appears only while something is still unset, since
 * a site with a saved connection and receiving on has plainly understood the model already.
 */
function sitepack_render_readiness() {
    $items = sitepack_readiness_items();
    if (!$items) { return; }

    $todo = 0;
    foreach ($items as $item) {
        if (empty($item['ok'])) { $todo++; }
    }

    printf('<div class="cargotide-readiness%s">', $todo ? '' : ' is-ready');
    echo '<ul>';

    foreach ($items as $key => $item) {
        printf(
            '<li class="%s"><span class="cargotide-dot" aria-hidden="true"></span><b>%s</b> %s',
            esc_attr(empty($item['ok']) ? 'cargotide-ready-todo' : 'cargotide-ready-ok'),
            esc_html((string) $item['label']),
            esc_html((string) $item['value'])
        );

        if (empty($item['ok']) && !empty($item['url']) && !empty($item['do'])) {
            printf(
                ' <a href="%s">%s</a>',
                esc_url((string) $item['url']),
                esc_html((string) $item['do'])
            );
        }

        echo '</li>';
    }

    echo '</ul>';

    if ($todo) {
        printf(
            '<p class="cargotide-ready-note">%s</p>',
            esc_html__('CargoTide has two ends. The site you push to needs it installed as well, with "Let another site push content here" turned on over there.', 'cargotide-copy-page-to-another-site')
        );
    }

    echo '</div>';
}

/* ------------------------------------------------------------- upgrade panel */

/**
 * What the paid add-on adds. One list, read by the panel here and by nothing else, so the
 * wording cannot drift from what is actually sold.
 *
 * @return array<int,array{0:string,1:string,2:string}> Dashicon, name, one line.
 */
function sitepack_pro_features() {
    return [
        ['dashicons-download',       __('Pull, not just push', 'cargotide-copy-page-to-another-site'),     __('Bring a live page back to local to work on it.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-warning',        __('Conflict detection', 'cargotide-copy-page-to-another-site'),      __('Warns when the target was edited after your last push, instead of overwriting it.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-backup',         __('Push history and undo', 'cargotide-copy-page-to-another-site'),   __('See every push, and roll one back on the receiving site in one click.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-list-view',      __('Push profiles', 'cargotide-copy-page-to-another-site'),           __('Saved rules: exclude fields, force draft status, remap terms, rewrite URLs.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-update',         __('Automatic sync', 'cargotide-copy-page-to-another-site'),          __('Publish here and it goes to the site you chose, with nobody pressing anything.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-controls-play',  __('Bulk push', 'cargotide-copy-page-to-another-site'),               __('Send a whole content type, in a queue that survives a timeout and a closed tab.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-groups',         __('Role-based targets', 'cargotide-copy-page-to-another-site'),      __('An editor can be given staging and never live.', 'cargotide-copy-page-to-another-site')],
        ['dashicons-editor-code',    __('WP-CLI', 'cargotide-copy-page-to-another-site'),                  __('wp cargotide push --to=live --id=123, for deploy pipelines.', 'cargotide-copy-page-to-another-site')],
    ];
}

/**
 * Where the add-on is sold. A constant, not a setting: it is product identity, not config.
 *
 * The store sells from /product/<slug>/, and CargoTide Pro has no product page yet, so this
 * points at the catalogue rather than at a 404. Repoint it the day the product page exists.
 */
if (!defined('SITEPACK_PRO_URL')) {
    define('SITEPACK_PRO_URL', 'https://shorezella.com/products/');
}

/**
 * The upgrade panel.
 *
 * Deliberately informational: an icon, a name and a line of description per feature, plus one
 * link. There is not a single form control in it, because a disabled toggle that mimics a real
 * setting reads to the wordpress.org review team as functionality locked behind payment. Shown
 * once per screen, dismissible for a day, and gone entirely once the add-on is active.
 */
function sitepack_render_pro_card() {
    /** Filter whether to show the upgrade panel. The paid add-on returns false. */
    if (!(bool) apply_filters('sitepack_show_upgrade_card', true)) { return; }

    $uid = get_current_user_id();
    if ($uid && get_transient('sitepack_upgrade_dismissed_' . $uid)) { return; }

    echo '<div class="shorezella-card cargotide-pro-card" id="cargotide-pro-card">';
    printf(
        '<button type="button" class="shorezella-dismiss cargotide-pro-card-close" id="cargotide-pro-card-close" aria-label="%1$s" title="%1$s"></button>',
        esc_attr__('Dismiss', 'cargotide-copy-page-to-another-site')
    );
    printf(
        '<h2>%s <span class="cargotide-pro-pill">PRO</span></h2>',
        esc_html__('Moving content to more than one site?', 'cargotide-copy-page-to-another-site')
    );
    printf(
        '<p>%s</p>',
        esc_html__('These are in CargoTide Pro. Images, the dry run, the rollback snapshot and your first connection stay free, and always will.', 'cargotide-copy-page-to-another-site')
    );

    echo '<div class="cargotide-featgrid">';
    foreach (sitepack_pro_features() as $f) {
        printf(
            '<div class="cargotide-feat"><span class="dashicons %s"></span>'
            . '<div><strong>%s</strong><p class="description">%s</p></div></div>',
            esc_attr($f[0]),
            esc_html($f[1]),
            esc_html($f[2])
        );
    }
    echo '</div>';

    printf(
        '<a class="button button-primary" href="%s" target="_blank" rel="noopener">%s</a>',
        esc_url(SITEPACK_PRO_URL),
        esc_html__('Upgrade to CargoTide Pro', 'cargotide-copy-page-to-another-site')
    );
    echo '</div>';
}

/** Hide the panel for a day for this user. Per user, never site wide. */
function sitepack_ajax_dismiss_upgrade() {
    check_ajax_referer('sitepack_admin', 'nonce');
    if (!current_user_can(sitepack_admin_cap())) {
        wp_send_json_error(['message' => __('You are not allowed to do that.', 'cargotide-copy-page-to-another-site')], 403);
    }
    $uid = get_current_user_id();
    if ($uid) {
        set_transient('sitepack_upgrade_dismissed_' . $uid, 1, DAY_IN_SECONDS);
    }
    wp_send_json_success([]);
}
add_action('wp_ajax_sitepack_dismiss_upgrade', 'sitepack_ajax_dismiss_upgrade');
