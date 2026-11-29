<?php
/**
 * The "Push to a site" tab, and the AJAX relay behind its progress bar.
 *
 * The browser drives the upload one chunk at a time. That is not decoration: it is the only way
 * to move 25MB through a PHP request budget without asking the operator to sit and hope. Each
 * chunk is its own admin-ajax call, each one is short, and a failure names the chunk it died on
 * instead of leaving a half-written file somewhere.
 *
 * The order is fixed and cannot be skipped from the browser, because the far site enforces it:
 * open, then every chunk, then plan, then apply. /apply refuses to run on a transfer that was
 * never planned, so no amount of poking at admin-ajax gets content onto the far site without
 * the dry run having been produced first.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/* --------------------------------------------------------------- ajax relay */

/**
 * Shared front door for the four push actions.
 *
 * @return array{conn: array, tx: string} Connection and transfer id.
 */
function sitepack_ajax_gate() {
    if (!current_user_can(sitepack_admin_cap())) {
        wp_send_json_error(['message' => __('You are not allowed to push content.', 'cargotide-copy-page-to-another-site')], 403);
    }
    check_ajax_referer('sitepack_push', 'nonce');

    $conn = sitepack_connection(isset($_POST['conn']) ? sanitize_key(wp_unslash($_POST['conn'])) : '');
    if (!$conn) {
        wp_send_json_error(['message' => __('No such connection.', 'cargotide-copy-page-to-another-site')], 400);
    }

    $tx = isset($_POST['tx']) ? sanitize_text_field(wp_unslash($_POST['tx'])) : '';
    if ('' !== $tx && !preg_match('/^[a-f0-9]{32}$/', $tx)) {
        wp_send_json_error(['message' => __('Bad transfer id.', 'cargotide-copy-page-to-another-site')], 400);
    }

    return ['conn' => $conn, 'tx' => $tx];
}

/**
 * Fire `sitepack_before_open`, and return what it decided.
 *
 * ONE place fires this filter, and it is here, in the plugin whose prefix the hook carries.
 * The Pro add-on pushes from two more places of its own, WP-CLI and automatic sync, and both
 * have to honour the same filter or a saved profile would apply only when a person was
 * watching. Firing it from there would mean a `sitepack_` hook invoked by `cargotide-pro`,
 * which is a Plugin Check warning and, more to the point, leaves nobody obviously in charge
 * of the extension point. Pro calls this instead.
 *
 * @param int[] $items Post ids about to be packaged.
 * @param array $conn  The connection being pushed to.
 * @return array
 */
function sitepack_filter_before_open($items, $conn) {
    /**
     * Filter what is about to be sent, just before the package is built.
     *
     * An add-on applies a saved profile here: drop an item, force a status, remap a term.
     * Passthrough in the free plugin. Anything returned is re-validated by the caller, so a
     * filter cannot widen the selection into content the current user may not push.
     *
     * @param int[] $items Post ids.
     * @param array $conn  The connection being pushed to.
     */
    return (array) apply_filters('sitepack_before_open', (array) $items, $conn);
}

/**
 * Fire `sitepack_after_push`. Owned here for the same reason as the filter above.
 *
 * @param array  $conn     The connection pushed to.
 * @param string $transfer Transfer id.
 * @param array  $result   The decoded /apply response.
 * @param string $package  Path of the package that was sent, if it is still known.
 * @return void
 */
function sitepack_do_after_push($conn, $transfer, $result, $package) {
    /**
     * Fires after content has been applied on the far site.
     *
     * This is where an add-on writes a push history row, which is also what makes a remote
     * undo possible: the receiving site already took a rollback snapshot, and this is the
     * only moment the SENDING site knows which transfer produced it.
     *
     * @param array  $conn     The connection pushed to.
     * @param string $transfer The transfer id, which names the snapshot on the far side.
     * @param array  $result   The decoded /apply response.
     * @param string $package  Path of the package that was sent, if it is still known.
     */
    do_action('sitepack_after_push', $conn, $transfer, $result, $package);
}

/**
 * Resolve a package file name to a path inside the packages folder, and nowhere else.
 *
 * @param string $name Submitted name.
 * @return string|false
 */
function sitepack_ajax_package($name) {
    $name = basename(sanitize_file_name($name));
    $file = sitepack_uploads_sub('packages') . '/' . $name;
    if (!is_file($file) || 'zip' !== strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
        return false;
    }
    return $file;
}

add_action('wp_ajax_sitepack_push_open', function () {
    $g = sitepack_ajax_gate();

    /* Two ways to say what to send. `items` is a live selection from a row action, a bulk
       action or the export list, and the package is built here and now. `pkg` is a package
       that already exists on disk. Building on demand is what removes the "go and make a zip
       first" step; the file it produces is an ordinary package and is listed like any other. */
    $items = [];
    if (!empty($_POST['items'])) {  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sitepack_ajax_gate(), line 31.
        foreach (explode(',', sanitize_text_field(wp_unslash($_POST['items']))) as $id) {  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sitepack_ajax_gate(), line 31.
            $id   = (int) $id;
            $post = $id ? get_post($id) : null;
            if ($post && sitepack_pushable($post->post_type) && current_user_can('edit_post', $id)) {
                $items[] = $id;
            }
        }
    }

    $items = sitepack_filter_before_open($items, $g['conn']);

    $items = array_values(array_filter(array_map('intval', $items), static function ($id) {
        $post = $id ? get_post($id) : null;
        return $post && sitepack_pushable($post->post_type) && current_user_can('edit_post', $id);
    }));

    if ($items) {
        $built = sitepack_build_package(array_unique($items));
        if (is_wp_error($built)) {
            wp_send_json_error(['message' => $built->get_error_message()], 400);
        }
        $file = $built['zip'];
        if (!empty($built['missing'])) {
            /* Not fatal, but the operator has to know before it lands on a live site. */
            $file_note = sprintf(
                /* translators: %d: number of image files. */
                _n('%d image file was missing from this site and could not be packaged.',
                   '%d image files were missing from this site and could not be packaged.',
                   count($built['missing']), 'cargotide-copy-page-to-another-site'),
                count($built['missing'])
            );
        }
    } else {
        /* sanitize_file_name() here as well as inside the helper, which does the same thing
           to the same value. Doing it where the request is READ is what makes it visible. */
        $file = sitepack_ajax_package(isset($_POST['pkg']) ? sanitize_file_name(wp_unslash($_POST['pkg'])) : '');  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sitepack_ajax_gate(), line 31.
    }

    if (!$file) {
        wp_send_json_error(['message' => __('Nothing to send. Pick a package, or start from a piece of content.', 'cargotide-copy-page-to-another-site')], 400);
    }

    $open = sitepack_push_open($g['conn'], $file);
    if (is_wp_error($open)) {
        wp_send_json_error(['message' => $open->get_error_message()], 400);
    }

    /* The path is kept server side, keyed by transfer, so the browser never names a file again
       after this point. */
    set_transient('sitepack_out_' . $open['transfer'], [
        'file'  => $file,
        'chunk' => $open['chunk_size'],
        'conn'  => $g['conn']['id'],
    ], HOUR_IN_SECONDS);

    wp_send_json_success([
        'transfer' => $open['transfer'],
        'chunks'   => $open['chunks'],
        'size'     => size_format($open['size']),
        'target'   => $open['target']['name'],
        'home'     => $open['target']['home'],
        'package'  => basename($file),
        'note'     => isset($file_note) ? $file_note : '',
    ]);
});

add_action('wp_ajax_sitepack_push_chunk', function () {
    $g   = sitepack_ajax_gate();
    $out = get_transient('sitepack_out_' . $g['tx']);
    if (!is_array($out)) {
        wp_send_json_error(['message' => __('This push has expired. Start it again.', 'cargotide-copy-page-to-another-site')], 409);
    }

    $index = isset($_POST['index']) ? (int) $_POST['index'] : -1;  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- sitepack_ajax_gate(), line 31.
    $sent  = sitepack_push_chunk($g['conn'], $g['tx'], $out['file'], $index, (int) $out['chunk']);
    if (is_wp_error($sent)) {
        wp_send_json_error(['message' => $sent->get_error_message(), 'index' => $index], 400);
    }
    wp_send_json_success($sent);
});

add_action('wp_ajax_sitepack_push_plan', function () {
    $g    = sitepack_ajax_gate();
    $plan = sitepack_push_plan($g['conn'], $g['tx']);
    if (is_wp_error($plan)) {
        wp_send_json_error(['message' => $plan->get_error_message()], 400);
    }
    wp_send_json_success(['html' => sitepack_remote_plan_html($plan), 'transfer' => $g['tx']]);
});

add_action('wp_ajax_sitepack_push_apply', function () {
    $g   = sitepack_ajax_gate();
    $out = get_transient('sitepack_out_' . $g['tx']);
    $res = sitepack_push_apply($g['conn'], $g['tx']);
    if (is_wp_error($res)) {
        wp_send_json_error(['message' => $res->get_error_message()], 400);
    }
    delete_transient('sitepack_out_' . $g['tx']);

    sitepack_do_after_push($g['conn'], $g['tx'], $res,
        is_array($out) && isset($out['file']) ? $out['file'] : '');

    wp_send_json_success(['html' => sitepack_remote_result_html($res, $g['conn'])]);
});

add_action('wp_ajax_sitepack_push_drop', function () {
    $g = sitepack_ajax_gate();
    sitepack_push_drop($g['conn'], $g['tx']);
    delete_transient('sitepack_out_' . $g['tx']);
    wp_send_json_success([]);
});

/* ------------------------------------------------------------------ output */

/**
 * Render the far site's dry run.
 *
 * The plan comes back as the same structure sitepack_plan() builds locally, so this deliberately
 * mirrors the Import tab's table rather than inventing a second way of showing the same facts.
 *
 * @param array $payload Decoded /plan response.
 * @return string
 */
function sitepack_remote_plan_html($payload) {
    $plan   = isset($payload['plan']) ? $payload['plan'] : [];
    $target = isset($payload['target']) ? $payload['target'] : [];

    ob_start();

    printf(
        '<p class="cargotide-hint">%s</p>',
        esc_html(sprintf(
            /* translators: 1: site name, 2: site address. */
            __('This is what applying the package would do to %1$s (%2$s). Nothing has changed there yet.', 'cargotide-copy-page-to-another-site'),
            isset($target['name']) ? $target['name'] : '?',
            isset($target['home']) ? $target['home'] : '?'
        ))
    );

    foreach ((array) (isset($plan['warnings']) ? $plan['warnings'] : []) as $w) {
        printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html($w));
    }

    /* Never empty: an empty name would fall back to the Import tab's wording, which is the
       very confusion this is here to remove. */
    $dest = (isset($target['name']) && '' !== trim((string) $target['name']))
        ? (string) $target['name']
        : __('the other site', 'cargotide-copy-page-to-another-site');

    $sections = [
        'items'   => __('Content', 'cargotide-copy-page-to-another-site'),
        'media'   => __('Images', 'cargotide-copy-page-to-another-site'),
        'options' => __('Settings', 'cargotide-copy-page-to-another-site'),
    ];

    foreach ($sections as $key => $label) {
        $rows = (array) (isset($plan[$key]) ? $plan[$key] : []);
        if (!$rows) { continue; }
        /* This page sits on the SENDING site, so the id columns are named after the two
           sites rather than left as here and there, which read backwards from here. */
        sitepack_plan_table($label, $rows,
            sitepack_plan_columns($key, $rows, $dest));
    }

    return (string) ob_get_clean();
}

/**
 * Render the result of an apply.
 *
 * @param array $payload Decoded /apply response.
 * @param array $conn    Connection.
 * @return string
 */
function sitepack_remote_result_html($payload, $conn) {
    $result = isset($payload['result']) ? $payload['result'] : [];
    $log    = (array) (isset($result['log']) ? $result['log'] : []);

    ob_start();
    printf(
        '<div class="notice notice-success inline"><p>%s</p></div>',
        esc_html(sprintf(
            /* translators: %s: site label. */
            __('Applied on %s.', 'cargotide-copy-page-to-another-site'),
            $conn['label']
        ))
    );

    if ($log) {
        echo '<ul class="cargotide-log">';
        foreach ($log as $line) {
            printf('<li>%s</li>', esc_html((string) $line));
        }
        echo '</ul>';
    }

    printf(
        '<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
        esc_url($conn['url']),
        esc_html__('Open the site', 'cargotide-copy-page-to-another-site')
    );

    return (string) ob_get_clean();
}

/* --------------------------------------------------------------------- tab */

function sitepack_tab_push() {
    /* ---- form posts: save, delete, test ---- */
    $notice = null;

    /* Adding or removing a saved site is configuration, not pushing. An add-on can delegate
       pushing to an editor; it must not thereby let them point this site somewhere new or
       delete the target everyone else uses. Testing a connection stays available, because it
       only reports whether the site you already have still answers. */
    $may_manage = current_user_can(sitepack_settings_cap());

    if ($may_manage && isset($_POST['sitepack_conn_save'])) {
        check_admin_referer('sitepack');
        /* Each of these is sanitised with exactly the function sitepack_connection_save()
           already applies to it, moved to the point the request is read. The one exception is
           the credential: an application password or pairing key has to arrive byte for byte,
           and sanitize_text_field() would eat a `<` and leave a connection that fails to
           authenticate with nothing on screen to explain it. The save checks its shape, trims
           it, and encrypts it; it is never printed and never reaches a query. */
        $saved = sitepack_connection_save([
            'id'     => isset($_POST['conn_id'])    ? sanitize_key(wp_unslash($_POST['conn_id'])) : '',
            'label'  => isset($_POST['conn_label']) ? sanitize_text_field(wp_unslash($_POST['conn_label'])) : '',
            'url'    => isset($_POST['conn_url'])   ? esc_url_raw(wp_unslash($_POST['conn_url'])) : '',
            'auth'   => isset($_POST['conn_auth'])  ? sanitize_key(wp_unslash($_POST['conn_auth'])) : 'app',
            'user'   => isset($_POST['conn_user'])  ? sanitize_user(wp_unslash($_POST['conn_user']), true) : '',
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a credential, see above.
            'secret' => isset($_POST['conn_secret']) ? wp_unslash($_POST['conn_secret']) : '',
        ]);
        $notice = is_wp_error($saved)
            ? ['error', $saved->get_error_message()]
            : ['success', __('Connection saved. Test it before you rely on it.', 'cargotide-copy-page-to-another-site')];
    }

    if ($may_manage && isset($_POST['sitepack_conn_delete'])) {
        check_admin_referer('sitepack');
        sitepack_connection_delete(isset($_POST['conn_id']) ? sanitize_key(wp_unslash($_POST['conn_id'])) : '');
        $notice = ['success', __('Site removed. The credential was deleted with it.', 'cargotide-copy-page-to-another-site')];
    }

    if (isset($_POST['sitepack_conn_test'])) {
        check_admin_referer('sitepack');
        $conn = sitepack_connection(isset($_POST['conn_id']) ? sanitize_key(wp_unslash($_POST['conn_id'])) : '');
        if (!$conn) {
            $notice = ['error', __('No such connection.', 'cargotide-copy-page-to-another-site')];
        } else {
            $hello = sitepack_remote_hello($conn);
            $notice = is_wp_error($hello)
                ? ['error', $hello->get_error_message()]
                : ['success', sprintf(
                    /* translators: 1: site name, 2: WordPress version, 3: how the request was authenticated. */
                    __('Connected to %1$s, WordPress %2$s, authenticated by %3$s.', 'cargotide-copy-page-to-another-site'),
                    $hello['name'],
                    $hello['wp'],
                    $hello['auth']
                )];
        }
    }

    if ($notice) {
        sitepack_add_notice($notice[0], $notice[1]);
    }

    $connections = sitepack_connections();
    $packages    = sitepack_built_packages();
    $items       = sitepack_requested_items();

    /* ---- push panel ---- */
    echo '<div class="shorezella-card cargotide-push">';
    echo '<h2>' . esc_html__('Push content to another site', 'cargotide-copy-page-to-another-site') . '</h2>';

    if (!$connections) {
        /* The readiness line directly above already says there is no site saved, so
           repeating it here would be the third time the screen says it on one view. Say
           the part it does not: what saving one gets you, and that it is a one-off. */
        sitepack_empty_state(__('Save a site below, just once. After that every post, page and product gets a "Push to site" link when you hover it.', 'cargotide-copy-page-to-another-site'));
    } elseif (!$items && !$packages) {
        sitepack_empty_state(__('Nothing selected. Hover any post, page or product and click "Push to site", or tick several and use the "Push to a site" bulk action.', 'cargotide-copy-page-to-another-site'));
    } else {
        if ($items) {
            /* A selection arrived from a row action, a bulk action or the export list. Show it
               plainly: this is the last screen before content moves to another site. */
            printf('<p><strong>%s</strong></p>', esc_html(_n('Sending this:', 'Sending these:', count($items), 'cargotide-copy-page-to-another-site')));
            echo '<ul class="cargotide-sending">';
            foreach ($items as $id) {
                $obj = get_post_type_object(get_post_type($id));
                printf(
                    '<li><strong>%s</strong> <span>%s &middot; %s</span></li>',
                    esc_html(get_the_title($id)),
                    esc_html($obj ? $obj->labels->singular_name : get_post_type($id)),
                    esc_html(get_post_status($id))
                );
            }
            echo '</ul>';
            printf('<p class="cargotide-hint">%s</p>',
                esc_html__('Every image each one uses travels with it. The package is built when you press the button.', 'cargotide-copy-page-to-another-site'));
            printf('<input type="hidden" id="sitepack-items" value="%s" />', esc_attr(implode(',', $items)));
        }

        echo '<table class="form-table" role="presentation">';

        if (!$items) {
            echo '<tr><th scope="row"><label for="sitepack-pkg">' . esc_html__('Package', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
            sitepack_tip([
                __('Select a package that you have already built on the Export tab. If this list is empty, open that tab and build one first.', 'cargotide-copy-page-to-another-site'),
                __('To send a single page without building a package first, hover over it in your Pages list and click "Push to site".', 'cargotide-copy-page-to-another-site'),
                __('Example: cargotide-page-pricing-20261008-101500', 'cargotide-copy-page-to-another-site'),
            ]);
            echo '<select id="sitepack-pkg" class="regular-text">';
            foreach ($packages as $pkg) {
                printf(
                    '<option value="%s">%s (%s)</option>',
                    esc_attr($pkg['name']),
                    esc_html($pkg['name']),
                    esc_html(size_format($pkg['size']))
                );
            }
            echo '</select></td></tr>';
        }

        echo '<tr><th scope="row"><label for="sitepack-conn">' . esc_html__('Send it to', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
        sitepack_tip([
            __('Choose which of your saved sites will receive this package.', 'cargotide-copy-page-to-another-site'),
            __('The receiving site unpacks the file and shows you a list of everything it would change. Nothing is saved there until you have reviewed that list and clicked Apply.', 'cargotide-copy-page-to-another-site'),
            __('Example: send from your staging site to your live site, review the list, then apply it.', 'cargotide-copy-page-to-another-site'),
        ]);
        echo '<select id="sitepack-conn" class="regular-text">';
        foreach ($connections as $c) {
            printf(
                '<option value="%s">%s - %s</option>',
                esc_attr($c['id']),
                esc_html($c['label']),
                esc_html($c['url'])
            );
        }
        echo '</select></td></tr></table>';

        printf(
            '<p class="cargotide-actions"><button type="button" class="button button-primary" id="sitepack-push-go">%s</button>'
            . '<button type="button" class="button" id="sitepack-push-cancel" hidden>%s</button></p>',
            esc_html__('Upload and show me the dry run', 'cargotide-copy-page-to-another-site'),
            esc_html__('Cancel', 'cargotide-copy-page-to-another-site')
        );

        echo '<div id="sitepack-progress" hidden><div class="sitepack-bar"><span></span></div><p class="sitepack-status"></p></div>';
        echo '<div id="sitepack-plan"></div>';
        echo '<div id="sitepack-done"></div>';
    }
    echo '</div>';

    /* ---- saved connections ---- */
    /* Only when there is something to list. An empty "Sites you can push to" card sat
       between the reader and the "Add a site" form immediately below it, saying "No
       sites yet. Add the first one below." - a whole card spent pointing at the next
       card. The list appears the moment it has a row. */
    if ($connections) {
        echo '<div class="shorezella-card">';
        echo '<h2>' . esc_html__('Sites you can push to', 'cargotide-copy-page-to-another-site') . '</h2>';
        echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
        printf(
            '<th>%s</th><th>%s</th><th>%s</th><th class="cargotide-state">%s</th><th>%s</th></tr></thead><tbody>',
            esc_html__('Name', 'cargotide-copy-page-to-another-site'),
            esc_html__('Address', 'cargotide-copy-page-to-another-site'),
            esc_html__('Signs in as', 'cargotide-copy-page-to-another-site'),
            esc_html__('Credential', 'cargotide-copy-page-to-another-site'),
            esc_html__('Actions', 'cargotide-copy-page-to-another-site')
        );
        foreach ($connections as $c) {
            echo '<tr><td><strong>' . esc_html($c['label']) . '</strong></td>';
            echo '<td><code>' . esc_html($c['url']) . '</code></td>';
            echo '<td>' . esc_html('app' === $c['auth'] ? $c['user'] : __('pairing key', 'cargotide-copy-page-to-another-site')) . '</td>';
            echo '<td class="cargotide-state">' . esc_html(sitepack_secret_describe($c['secret'])) . '</td>';

            /* Every action in the row is the same small pill, so a column of them lines up. */
            echo '<td><div class="cargotide-rowactions">';
            echo '<form method="post" class="cargotide-inline">';
            wp_nonce_field('sitepack');
            printf('<input type="hidden" name="conn_id" value="%s" />', esc_attr($c['id']));
            printf('<button class="button button-small button-primary" name="sitepack_conn_test" value="1">%s</button>', esc_html__('Test', 'cargotide-copy-page-to-another-site'));
            if ($may_manage) {
                printf(
                    '<button class="button button-small" name="sitepack_conn_delete" value="1" data-cargotide-confirm="drop">%s</button>',
                    esc_html__('Remove', 'cargotide-copy-page-to-another-site')
                );
            }
            echo '</form>';

            /**
             * Filter extra buttons on a saved connection's row.
             *
             * An add-on returns ready-made markup here for Pull, Profile or History, so it
             * never has to reproduce this table to add a control to it.
             *
             * @param string[] $buttons HTML fragments.
             * @param array    $conn    The connection.
             */
            foreach ((array) apply_filters('sitepack_connection_actions', [], $c) as $extra) {
                echo wp_kses_post($extra);
            }

            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
        echo '</div>';
    }

    /* ---- add a connection ---- */
    if (!$may_manage) {
        /* Someone who may push but may not configure. Say so plainly rather than drawing a
           form whose POST would be refused. */
        sitepack_notice('info', __('You can push to the sites listed above. Adding or removing a site is done by an administrator.', 'cargotide-copy-page-to-another-site'));
        return;
    }

    echo '<form method="post" class="cargotide-settings">';
    wp_nonce_field('sitepack');
    echo '<h2>' . esc_html__('Add a site', 'cargotide-copy-page-to-another-site') . '</h2>';

    /* What the second site IS, said once, where the decision is made. Everything downstream
       assumes a direction: the dry run, the status rule, the conflict warning, and what a Pro
       license has to cover. Somebody who reads this form as "connect two sites" rather than
       "name the site I publish to" makes a different and more expensive decision. */
    echo '<p class="cargotide-intro">'
       . esc_html__('This is the site you publish TO. CargoTide is built for working on a staging or local copy and sending finished content to the live site.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    echo '<table class="form-table" role="presentation"><tbody>';

    echo '<tr><th scope="row"><label for="conn_label">' . esc_html__('Name', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('A label for your own reference, so that you can tell your saved sites apart. It is not used for anything else.', 'cargotide-copy-page-to-another-site'),
        __('Example: Live site, Client staging, or Agency demo', 'cargotide-copy-page-to-another-site'),
    ]);
    printf('<input name="conn_label" id="conn_label" type="text" class="regular-text" placeholder="%s" />', esc_attr__('Live site', 'cargotide-copy-page-to-another-site'));
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="conn_url">' . esc_html__('Address', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('The web address of the site you are sending to, exactly as you would type it into a browser.', 'cargotide-copy-page-to-another-site'),
        __('CargoTide must also be installed on that site, with "Let another site push content here" turned on in its Settings tab.', 'cargotide-copy-page-to-another-site'),
        __('Example: https://www.example.com', 'cargotide-copy-page-to-another-site'),
    ]);
    echo '<input name="conn_url" id="conn_url" type="url" class="regular-text code" placeholder="https://example.com" required />';
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Sign in with', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('How this site proves its identity to the site you are sending to. You create the credential on the receiving site, and you can revoke it there at any time.', 'cargotide-copy-page-to-another-site'),
        __('An application password is WordPress\'s own feature and is the correct choice in almost every case. Choose a pairing key only if application passwords are rejected, which happens on a small number of hosts.', 'cargotide-copy-page-to-another-site'),
        __('Example: on most hosts, choose "An application password".', 'cargotide-copy-page-to-another-site'),
    ], true);
    printf(
        '<fieldset><label><input type="radio" name="conn_auth" value="app" checked /> %s</label><br />'
        . '<label><input type="radio" name="conn_auth" value="key" /> %s</label></fieldset>',
        esc_html__('An application password (recommended)', 'cargotide-copy-page-to-another-site'),
        esc_html__('A CargoTide pairing key', 'cargotide-copy-page-to-another-site')
    );
    /* Where the credential comes from, which this form never said. Nothing is generated on
       THIS site: both halves are made on the site you are pushing to. Without that sentence,
       choosing "a pairing key" reads as a promise that this screen will hand you one. */
    printf(
        '<p class="cargotide-authhint" data-cargotide-authhint="app">%s</p>'
        . '<p class="cargotide-authhint" data-cargotide-authhint="key">%s</p>',
        esc_html__('Create it on the other site: Users, then Profile, then Application Passwords. Paste it below.', 'cargotide-copy-page-to-another-site'),
        esc_html__('Generate it on the other site: Tools, then CargoTide, then Settings, then "Generate a pairing key". It is shown there for 15 minutes. Paste it below. Nothing is generated on this site.', 'cargotide-copy-page-to-another-site')
    );
    echo '</td></tr>';

    /* Only an application password belongs to an account, so this row goes away entirely
       when the pairing key is chosen rather than sitting there asking to be left empty. */
    echo '<tr data-cargotide-authrow="app"><th scope="row"><label for="conn_user">' . esc_html__('Username there', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('The login name of the account that you created the application password for, on the receiving site. Enter it exactly as it appears there, including capitalization.', 'cargotide-copy-page-to-another-site'),
        __('Example: if you sign in to that site as editor_jane, enter editor_jane', 'cargotide-copy-page-to-another-site'),
    ]);
    echo '<input name="conn_user" id="conn_user" type="text" class="regular-text" autocomplete="off" />';
    echo '</td></tr>';

    printf(
        '<tr><th scope="row"><label for="conn_secret">'
        . '<span data-cargotide-authlabel data-cargotide-label-app="%1$s" data-cargotide-label-key="%2$s">%1$s</span>'
        . '</label></th><td>',
        esc_attr__('Application password', 'cargotide-copy-page-to-another-site'),
        esc_attr__('Pairing key', 'cargotide-copy-page-to-another-site')
    );
    sitepack_tip([
        __('Paste the application password or pairing key here. It is stored encrypted and is never displayed again, so keep your own copy until you have confirmed that the connection works.', 'cargotide-copy-page-to-another-site'),
        __('To keep it out of the database entirely, define it in wp-config.php and enter the constant name here instead.', 'cargotide-copy-page-to-another-site'),
        __('Example: constant:CARGOTIDE_LIVE_KEY', 'cargotide-copy-page-to-another-site'),
    ]);
    printf(
        '<input name="conn_secret" id="conn_secret" type="password" class="regular-text code"'
        . ' autocomplete="new-password" placeholder="%1$s"'
        . ' data-cargotide-placeholder-app="%1$s" data-cargotide-placeholder-key="%2$s" />',
        esc_attr__('abcd efgh ijkl mnop qrst uvwx', 'cargotide-copy-page-to-another-site'),
        esc_attr__('64 letters and numbers, from the other site', 'cargotide-copy-page-to-another-site')
    );
    echo '</td></tr>';

    echo '</tbody></table>';
    printf('<p class="cargotide-actions"><button class="button button-primary" name="sitepack_conn_save" value="1">%s</button></p>', esc_html__('Save connection', 'cargotide-copy-page-to-another-site'));
    echo '</form>';
}
