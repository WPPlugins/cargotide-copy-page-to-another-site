<?php
/**
 * Activity log: a short, capped feed of what CargoTide did on this site.
 *
 * The same shape AltTide ships, because a screen that exists in more than one product should
 * be the same screen in both: one non-autoloaded option, newest first, a hard cap, a Clear
 * button behind the confirm modal, and an empty state that says what will fill it.
 *
 * WHAT THIS IS NOT. CargoTide Pro has a History tab, and the two are deliberately different
 * things rather than the same thing twice. This is a FEED: five lines of "what happened",
 * capped, with no detail beyond a sentence and no way back. Pro's History is a database table
 * with a row per transfer, every item it carried, and a rollback. Anyone who needs to know
 * what a push actually did, or to undo one, needs Pro; this answers "did that work?" and
 * "when did I last send this?", which every install should be able to answer about itself.
 *
 * Keep that line when adding to either. A free log that grows per-item detail or an undo is
 * not a better free plugin, it is the paid one given away.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/** How many entries are kept. The option is non-autoloaded, but it is still one row. */
const SITEPACK_ACTIVITY_MAX = 200;

/**
 * Record one thing that happened.
 *
 * Deliberately forgiving: anything that logs is doing it as a side effect of real work, and a
 * log that can break a push is worse than no log at all.
 *
 * @param string $type    One of: export, push, import, receive, site.
 * @param string $summary One human sentence. Already decoded, never HTML.
 * @param string $site    Optional site this concerned, as a host or a label.
 * @return void
 */
function sitepack_log_event($type, $summary, $site = '') {
    $log = get_option('sitepack_activity', []);
    if (!is_array($log)) { $log = []; }

    array_unshift($log, [
        'type'    => (string) $type,
        'summary' => (string) $summary,
        'site'    => (string) $site,
        'user'    => get_current_user_id(),
        'time'    => time(),
    ]);

    if (count($log) > SITEPACK_ACTIVITY_MAX) {
        $log = array_slice($log, 0, SITEPACK_ACTIVITY_MAX);
    }

    update_option('sitepack_activity', $log, false);
}

/**
 * The most recent entries, newest first.
 *
 * @param int $limit How many.
 * @return array
 */
function sitepack_get_activity($limit = 100) {
    $log = get_option('sitepack_activity', []);
    if (!is_array($log)) { return []; }
    return array_slice($log, 0, (int) $limit);
}

/**
 * Label, dashicon and colour for an activity type.
 *
 * The colours are the brand gradient's own stops, so the column reads as one family rather
 * than as a traffic light. Nothing here means "good" or "bad": a failure says so in its text.
 *
 * @param string $type Activity type.
 * @return array [label, dashicon class, colour]
 */
function sitepack_activity_meta($type) {
    $map = [
        'export'  => [__('Package built', 'cargotide-copy-page-to-another-site'), 'dashicons-download', '#16808e'],
        'push'    => [__('Pushed out', 'cargotide-copy-page-to-another-site'), 'dashicons-migrate', '#1e88c7'],
        'import'  => [__('Package applied', 'cargotide-copy-page-to-another-site'), 'dashicons-upload', '#2db4c0'],
        'receive' => [__('Push received', 'cargotide-copy-page-to-another-site'), 'dashicons-admin-site-alt3', '#27a4c2'],
        'site'    => [__('Saved site', 'cargotide-copy-page-to-another-site'), 'dashicons-admin-links', '#8a94a6'],
    ];
    return isset($map[$type]) ? $map[$type] : [ucfirst($type), 'dashicons-marker', '#8a94a6'];
}

/** Render the Activity tab. */
function sitepack_tab_activity() {
    $rows = sitepack_get_activity(100);

    echo '<div class="shorezella-card">';
    echo '<h2>' . esc_html__('Recent activity', 'cargotide-copy-page-to-another-site') . '</h2>';

    if (!$rows) {
        echo '<p>' . esc_html__('Nothing yet. Build a package, push to a site, or import one, and it will be listed here.', 'cargotide-copy-page-to-another-site') . '</p>';
        echo '</div>';
        return;
    }

    printf(
        /* Its OWN class, not `.cargotide-actions`. That one means "a row of buttons, one of
           them primary", so its rule outlines everything that is not `.button-primary`. Here
           there is a single button and nothing for it to be secondary to, and AltTide already
           settled what this control looks like: filled, and on the right above the table. */
        '<div class="cargotide-activity-actions"><form method="post" action="%s" class="cargotide-inline">',
        esc_url(admin_url('admin-post.php'))
    );
    /* Core prints its own hidden fields. Taking that markup back as a string and passing it
       through printf reads as unescaped output, and a reader cannot tell a blob of HTML that
       came from core apart from one built out of a request. Let core do the echoing. */
    wp_nonce_field('sitepack_clear_activity');
    printf(
        '<input type="hidden" name="action" value="sitepack_clear_activity">'
        /* The attribute goes on the BUTTON, never on the form: the handler re-clicks the
           element it matched, and clicking a form submits nothing. */
        . '<button type="submit" class="button" data-cargotide-confirm="clearlog">%s</button>'
        . '</form></div>',
        esc_html__('Clear activity log', 'cargotide-copy-page-to-another-site')
    );

    echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
    printf('<th style="width:160px">%s</th>', esc_html__('Action', 'cargotide-copy-page-to-another-site'));
    printf('<th>%s</th>', esc_html__('Detail', 'cargotide-copy-page-to-another-site'));
    printf('<th style="width:220px">%s</th>', esc_html__('Site', 'cargotide-copy-page-to-another-site'));
    printf('<th style="width:140px">%s</th>', esc_html__('When', 'cargotide-copy-page-to-another-site'));
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $type = isset($row['type']) ? (string) $row['type'] : '';
        list($label, $icon, $colour) = sitepack_activity_meta($type);
        $time = isset($row['time']) ? (int) $row['time'] : 0;

        echo '<tr>';
        printf(
            '<td><span class="dashicons %s" style="color:%s" aria-hidden="true"></span> %s</td>',
            esc_attr($icon),
            esc_attr($colour),
            esc_html($label)
        );
        printf('<td>%s</td>', esc_html(isset($row['summary']) ? $row['summary'] : ''));
        printf('<td>%s</td>', esc_html(isset($row['site']) && '' !== $row['site'] ? $row['site'] : '-'));
        printf(
            '<td>%s</td>',
            $time
                /* translators: %s: how long ago, e.g. "5 mins". */
                ? esc_html(sprintf(__('%s ago', 'cargotide-copy-page-to-another-site'), human_time_diff($time)))
                : ''
        );
        echo '</tr>';
    }

    echo '</tbody></table></div>';
    printf(
        '<p class="description">%s</p>',
        esc_html(sprintf(
            /* translators: %d: how many entries are kept. */
            __('The most recent %d actions are kept. This is a summary, not a record of what a push changed: CargoTide Pro keeps that, per transfer, with a rollback.', 'cargotide-copy-page-to-another-site'),
            SITEPACK_ACTIVITY_MAX
        ))
    );
    echo '</div>';
}

/** Handle "Clear activity log". */
function sitepack_handle_clear_activity() {
    if (!current_user_can(sitepack_admin_cap())) {
        wp_die(esc_html__('Permission denied.', 'cargotide-copy-page-to-another-site'));
    }
    check_admin_referer('sitepack_clear_activity');

    delete_option('sitepack_activity');

    wp_safe_redirect(sitepack_url(['tab' => 'activity', 'cleared' => 1]));
    exit;
}
add_action('admin_post_sitepack_clear_activity', 'sitepack_handle_clear_activity');

/* ------------------------------------------------------------------ recorders */

/**
 * A package arrived and was applied here, by hand or over the wire.
 *
 * Hooked rather than called, so the manual upload on the Import tab and a push that lands on
 * the REST endpoint both record the same way and neither can be forgotten.
 */
add_action('sitepack_applied', function ($manifest, $touched, $log) {
    $count  = is_array($touched) ? count($touched) : 0;
    $source = '';
    if (is_array($manifest) && !empty($manifest['source'])) {
        $source = (string) $manifest['source'];
    }

    /* Every manifest carries a source, so it cannot tell a push that landed on the REST
       endpoint from a zip somebody uploaded on the Import tab. The request can. */
    $over_the_wire = defined('REST_REQUEST') && REST_REQUEST;

    sitepack_log_event(
        $over_the_wire ? 'receive' : 'import',
        sprintf(
            /* translators: %d: how many items. */
            _n('%d item applied.', '%d items applied.', $count, 'cargotide-copy-page-to-another-site'),
            $count
        ),
        $source
    );
}, 10, 3);

/**
 * A push finished. It records whether it worked, because "did that go?" is the question this
 * tab exists to answer and a silent failure is the one worth finding later.
 */
add_action('sitepack_after_push', function ($conn, $tx, $res, $file) {
    $site = '';
    if (is_array($conn)) {
        $site = !empty($conn['label']) ? (string) $conn['label'] : (string) (isset($conn['url']) ? $conn['url'] : '');
    }

    if (is_wp_error($res)) {
        sitepack_log_event('push', sprintf(
            /* translators: %s: the reason it failed. */
            __('Push failed: %s', 'cargotide-copy-page-to-another-site'),
            $res->get_error_message()
        ), $site);
        return;
    }

    /* No count here on purpose. `sitepack_apply()` returns its log, not a tally, and the
       tally only exists on the site that did the applying, which records its own entry. */
    sitepack_log_event('push', __('Package sent and applied.', 'cargotide-copy-page-to-another-site'), $site);
}, 10, 4);
