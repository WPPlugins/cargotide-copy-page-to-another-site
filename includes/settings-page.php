<?php
/**
 * The admin screen: Export, Import, Settings.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * The Documentation link that sits in the title band.
 *
 * One address per product, filterable so a site can point it at its own copy and so the paid
 * add-on can override the free plugin's. Returns markup rather than echoing, because it goes
 * inside the <h1> and an echoing helper used as an argument prints before the thing it
 * belongs to (see the house standard, A9).
 *
 * @return string
 */
function sitepack_docs_link_html() {
    $url = apply_filters('sitepack_docs_url', 'https://shorezella.com/docs/');
    if (!$url) { return ''; }
    return sprintf(
        ' <a class="shorezella-docs" href="%s" target="_blank" rel="noopener">'
        . '<span class="dashicons dashicons-book-alt" aria-hidden="true"></span>%s</a>',
        esc_url($url),
        esc_html__('Documentation', 'cargotide-copy-page-to-another-site')
    );
}

/**
 * Build the breadcrumb that sits between the title band and the tabs.
 *
 * The add-on calls this too, with its own trail, so the two products cannot drift into two
 * different breadcrumbs. Each step is ['label' => string, 'url' => string]; an empty url
 * means the step is the page you are on, which is the last one.
 *
 * Returns markup rather than echoing, for the same reason the Documentation link does.
 *
 * @param array $trail Steps, in order, outermost first.
 * @return string
 */
function sitepack_crumb_html(array $trail) {
    if (count($trail) < 2) { return ''; }

    $parts = [];
    foreach ($trail as $step) {
        $label = isset($step['label']) ? (string) $step['label'] : '';
        $url   = isset($step['url']) ? (string) $step['url'] : '';
        if ('' === $label) { continue; }
        if ('' !== $url) {
            $parts[] = sprintf('<a href="%s">%s</a>', esc_url($url), esc_html($label));
        } else {
            $parts[] = sprintf('<span class="shorezella-crumb-here" aria-current="page">%s</span>',
                esc_html($label));
        }
    }

    /* A <span>, not a <nav>: this goes inside the <h1>, and a heading may only hold phrasing
       content. The <h1> has to stay a direct child of .wrap for core's notice placement, so
       it is the only element that can position something over the band. */
    return ' <span class="shorezella-crumb">'
        . implode('<span aria-hidden="true">&rsaquo;</span>', $parts)
        . '</span>';
}

/**
 * This screen's own trail: Tools > CargoTide.
 *
 * @return string
 */
function sitepack_breadcrumb_html() {
    /** Filter the trail, so an add-on that re-parents the screen can correct it. */
    $trail = apply_filters('sitepack_breadcrumb', [
        ['label' => __('Tools', 'cargotide-copy-page-to-another-site'), 'url' => admin_url('tools.php')],
        ['label' => __('CargoTide', 'cargotide-copy-page-to-another-site'), 'url' => ''],
    ]);
    return sitepack_crumb_html((array) $trail);
}

add_action('admin_menu', function () {
    add_management_page(
        __('CargoTide - Copy WordPress Page to Another Site', 'cargotide-copy-page-to-another-site'),
        __('CargoTide', 'cargotide-copy-page-to-another-site'),
        sitepack_admin_cap(),
        SITEPACK_PAGE,
        'sitepack_screen'
    );
});

/**
 * Stream a built package.
 *
 * Handled on admin_init rather than while rendering, so the headers are still clean.
 */
add_action('admin_init', function () {
    if (!isset($_GET['sitepack_dl'], $_GET['page'])) { return; }
    if (SITEPACK_PAGE !== sanitize_key(wp_unslash($_GET['page']))) { return; }
    if (!current_user_can(sitepack_admin_cap())) {
        wp_die(esc_html__('You are not allowed to download packages.', 'cargotide-copy-page-to-another-site'));
    }
    check_admin_referer('sitepack_dl');

    $name = sanitize_file_name(wp_unslash($_GET['sitepack_dl']));
    $file = sitepack_uploads_sub('packages') . '/' . basename($name);
    if (!is_file($file) || 'zip' !== strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
        wp_die(esc_html__('No such package.', 'cargotide-copy-page-to-another-site'));
    }

    nocache_headers();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a file the admin just built.
    readfile($file);
    exit;
});

/**
 * "Push selected to a site", from the export list.
 *
 * The third way in to a push, alongside the row action and the bulk action: tick a few rows
 * and send them without building an intermediate zip by hand.
 *
 * On admin_init for the same reason as the download above. It ends in a redirect, and a tab
 * renders long after the admin header has gone out, so a redirect from there is dropped and
 * the button silently does nothing at all.
 */
add_action('admin_init', function () {
    if (!isset($_POST['sitepack_push_selected'], $_GET['page'])) { return; }
    if (SITEPACK_PAGE !== sanitize_key(wp_unslash($_GET['page']))) { return; }
    if (!current_user_can(sitepack_admin_cap())) { return; }
    check_admin_referer('sitepack');

    $ids = isset($_POST['ids']) ? array_map('absint', (array) wp_unslash($_POST['ids'])) : [];
    $ids = array_values(array_filter($ids));
    if (!$ids) {
        /* The queue is a static held for this request, so a notice added here still reaches
           the screen that renders a moment later. */
        sitepack_add_notice('warning', __('Nothing was ticked.', 'cargotide-copy-page-to-another-site'));
        return;
    }

    wp_safe_redirect(sitepack_push_link($ids));
    exit;
});

/**
 * @param array $args Query arguments.
 * @return string
 */
function sitepack_url($args = []) {
    return add_query_arg(array_merge(['page' => SITEPACK_PAGE], $args), admin_url('tools.php'));
}

/**
 * Content types a person would think of as content, as name => label.
 *
 * Plenty of types register an editor screen without being content: block patterns, navigation
 * menus, reusable templates, font families. Listing them makes the screen harder to read
 * without making it more capable, so they are filtered out in ONE place that both the export
 * list and the Settings checkboxes read. Offering a type on Settings that the export list then
 * refuses to show is worse than not offering it at all.
 *
 * @return array<string,string>
 */
function sitepack_candidate_types() {
    $skip = ['attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset',
             'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part',
             'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face'];

    /**
     * Filter the post types treated as plumbing rather than content.
     *
     * @param string[] $skip Post type names.
     */
    $skip = (array) apply_filters('sitepack_skip_types', $skip);

    /* Content that travels with a parent is never chosen on its own. A WooCommerce variation
       is meaningless without its product, and listing hidden plumbing beside real content is
       how an export screen stops being readable. */
    $skip = array_merge($skip, sitepack_all_child_types());

    $out = [];
    foreach (get_post_types(['show_ui' => true], 'objects') as $type) {
        if (in_array($type->name, $skip, true)) { continue; }
        $out[$type->name] = $type->labels->name;
    }
    return $out;
}

/** The types actually offered on the export screen, narrowed by the Settings tab. */
function sitepack_export_types() {
    $chosen = (array) sitepack_get_option('sitepack_post_types');

    $out = [];
    foreach (sitepack_candidate_types() as $name => $label) {
        if ($chosen && !in_array($name, $chosen, true)) { continue; }
        $out[$name] = $label;
    }

    /**
     * Filter the content types offered on the export screen.
     *
     * @param array<string,string> $out Post type name => label.
     */
    return (array) apply_filters('sitepack_export_types', $out);
}

function sitepack_screen() {
    if (!current_user_can(sitepack_admin_cap())) {
        wp_die(esc_html__('You are not allowed to use this tool.', 'cargotide-copy-page-to-another-site'));
    }

    $tabs = sitepack_tabs();

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only, no state change.
    $raw = isset($_REQUEST['tab']) ? sanitize_key(wp_unslash($_REQUEST['tab'])) : '';
    $tab = isset($tabs[$raw]) ? $raw : (string) key($tabs);

    echo '<div class="wrap shorezella-admin">';
    /** Filter the title in the band, so a white-label add-on can rename the screen. */
    echo '<h1>' . esc_html(apply_filters('sitepack_admin_page_title', __('CargoTide - Copy WordPress Page to Another Site', 'cargotide-copy-page-to-another-site')))
       . sitepack_breadcrumb_html()  // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
       . sitepack_docs_link_html()   // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
       . '</h1>';

    /* The tab strip is buffered along with the tab. A result has to print ABOVE the strip,
       and a tab only knows it saved something well after this point in the page, so neither
       can be echoed until the tab has run. */
    ob_start();

    echo '<nav class="nav-tab-wrapper">';
    foreach ($tabs as $k => $label) {
        printf(
            '<a href="%s" class="nav-tab%s">%s</a>',
            esc_url(sitepack_url(['tab' => $k])),
            $tab === $k ? ' nav-tab-active' : '',
            esc_html($label)
        );
    }
    echo '</nav>';

    $nav_html = (string) ob_get_clean();

    ob_start();

    switch ($tab) {
        case 'push':
            sitepack_tab_push();
            break;
        case 'import':
            sitepack_tab_import();
            break;
        case 'settings':
            sitepack_tab_settings();
            break;
        case 'activity':
            sitepack_tab_activity();
            break;
        case 'plugins':
            sitepack_tab_plugins();
            break;
        case 'export':
            sitepack_tab_export();
            break;
        default:
            /* A tab contributed through sitepack_screen_tabs renders itself. */
            do_action('sitepack_render_tab_' . $tab);
            break;
    }

    $tab_html = (string) ob_get_clean();

    /* Directly under the title band, which is exactly where core's common.js re-inserts any
       notice that is not marked `inline`. Printing it there in the first place is what stops
       the jump: a message printed below the tab strip paints there and is then yanked above
       it a moment later. */
    sitepack_screen_notices();

    echo $nav_html;   // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above

    /* Above the tab content rather than inside it, so it reads as a property of the screen
       and every tab gets it without knowing it exists. */
    sitepack_render_readiness();

    echo $tab_html;   // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above

    /* One upgrade panel per screen, and never on the tab that already advertises the
       add-on, so nothing is sold to the same person twice on one page. */
    if ('plugins' !== $tab) {
        sitepack_render_pro_card();
    }

    echo '</div>';
}

/* ------------------------------------------------------------------ export */

/** How many rows one page of the export list shows. */
define('SITEPACK_PER_PAGE', 20);

function sitepack_tab_export() {
    $types = sitepack_export_types();

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
    $raw  = isset($_REQUEST['ptype']) ? sanitize_key(wp_unslash($_REQUEST['ptype'])) : '';
    $type = isset($types[$raw]) ? $raw : (string) key($types);

    if (isset($_POST['sitepack_export'])) {
        check_admin_referer('sitepack');
        $ids = isset($_POST['ids']) ? array_map('absint', (array) wp_unslash($_POST['ids'])) : [];
        $ids = array_filter($ids);

        if (!$ids) {
            sitepack_add_notice('warning', __('Nothing was ticked.', 'cargotide-copy-page-to-another-site'));
        } else {
            $result = sitepack_build_package($ids);
            if (is_wp_error($result)) {
                sitepack_add_notice('error', $result->get_error_message());
            } else {
                sitepack_export_success($result);
            }
        }
    }

    if (isset($_POST['sitepack_rm'])) {
        check_admin_referer('sitepack');
        $f = sitepack_uploads_sub('packages') . '/'
           . basename(sanitize_file_name(wp_unslash($_POST['sitepack_rm'])));
        if (is_file($f) && 'zip' === strtolower(pathinfo($f, PATHINFO_EXTENSION))) {
            wp_delete_file($f);
            sitepack_add_notice('info', __('Package deleted.', 'cargotide-copy-page-to-another-site'));
        }
    }

    if (!$types) {
        echo '<div class="shorezella-card">';
        echo '<h2>' . esc_html__('Export from this site', 'cargotide-copy-page-to-another-site') . '</h2>';
        sitepack_empty_state(__('No content types are listed. Open the Settings tab and pick at least one, or clear every box there to list them all.', 'cargotide-copy-page-to-another-site'));
        echo '</div>';
        return;
    }

    /* ---- the list ---- */
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
    $page  = isset($_REQUEST['paged']) ? absint(wp_unslash($_REQUEST['paged'])) : 1;
    $page  = max(1, $page);
    $args  = [
        'post_type'      => $type,
        'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
        'posts_per_page' => SITEPACK_PER_PAGE,
        'paged'          => $page,
        'orderby'        => 'modified',
        'order'          => 'DESC',
    ];
    $query = new WP_Query($args);

    /* Clamp rather than showing an empty page past the end: a list that shrank between two
       page loads would otherwise strand the reader on nothing. */
    $pages = max(1, (int) $query->max_num_pages);
    if ($page > $pages) {
        $page          = $pages;
        $args['paged'] = $page;
        $query         = new WP_Query($args);
    }

    echo '<form method="post" data-cargotide="export-form">';
    wp_nonce_field('sitepack');
    echo '<input type="hidden" name="ptype" value="' . esc_attr($type) . '">';
    echo '<input type="hidden" name="paged" value="' . (int) $page . '">';

    echo '<h2>' . esc_html__('Export from this site', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<p class="cargotide-intro">'
       . esc_html__('Pick a content type, tick what you want, and build a package. It carries the full content plus every image the item uses, at every size, with alt text and media folders. Download it, then upload it on the other site under Import a package.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    echo '<ul class="subsubsub cargotide-types">';
    $links = [];
    foreach ($types as $t => $label) {
        $counts = wp_count_posts($t);
        $n      = (int) $counts->publish + (int) $counts->draft;
        $links[] = sprintf(
            '<li><a href="%s"%s>%s <span class="count cargotide-count">(%d)</span></a></li>',
            esc_url(sitepack_url(['ptype' => $t])),
            $t === $type ? ' class="current"' : '',
            esc_html($label),
            $n
        );
    }
    echo wp_kses_post(implode(' | ', $links));
    echo '</ul>';

    if (!$query->posts) {
        sitepack_empty_state(__('Nothing of this type yet. Zella has the hold ready for when there is.', 'cargotide-copy-page-to-another-site'));
        echo '</form>';
        sitepack_list_built();
        return;
    }

    echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
    echo '<td class="check-column"><input type="checkbox" data-cargotide="check-all" '
       . 'aria-label="' . esc_attr__('Select all', 'cargotide-copy-page-to-another-site') . '"></td>';
    echo '<th>' . esc_html__('Title', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Slug', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Status', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Last changed', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th class="cargotide-num">' . esc_html__('Images', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($query->posts as $p) {
        echo '<tr><th class="check-column">';
        printf(
            '<input type="checkbox" name="ids[]" value="%d" data-cargotide="row" aria-label="%s">',
            (int) $p->ID,
            esc_attr(sprintf(
                /* translators: %s: content title. */
                __('Select %s', 'cargotide-copy-page-to-another-site'),
                $p->post_title
            ))
        );
        echo '</th>';

        /* Say so when ticking one row actually sends several. A variable product is one
           product plus a hidden row per variation, and a count that appears from nowhere in
           the dry run reads as a bug. */
        $kids  = sitepack_child_count($p->ID);
        $badge = $kids ? sprintf(
            /* translators: %d: number of extra rows, for example product variations. */
            _n('+%d variation', '+%d variations', $kids, 'cargotide-copy-page-to-another-site'),
            $kids
        ) : '';

        printf(
            '<td><strong>%s</strong> <span class="cargotide-id">#%d</span>%s</td>'
            . '<td><code class="cargotide-slug">%s</code></td><td>%s</td><td>%s</td>'
            . '<td class="cargotide-num">%d</td></tr>',
            esc_html($p->post_title),
            (int) $p->ID,
            /* Escaped HERE, not stored pre-escaped. A variable that already holds markup
               looks exactly like one that holds a request, at the only place it matters. */
            '' === $badge ? '' : ' <span class="cargotide-kids">' . esc_html($badge) . '</span>',
            esc_html($p->post_name),
            esc_html($p->post_status),
            esc_html(get_the_modified_date('Y-m-d H:i', $p)),
            (int) sitepack_media_count($p->ID)
        );
    }
    echo '</tbody></table></div>';

    sitepack_pager($page, $pages, (int) $query->found_posts, $type);

    echo '<p class="cargotide-actions">';
    printf(
        '<button class="button button-primary" name="sitepack_export" value="1">%s</button> ',
        esc_html__('Build package from selected', 'cargotide-copy-page-to-another-site')
    );
    /* Only offered once there is somewhere to send it; otherwise the button leads to a
       screen that can only tell the reader to go and add a site. */
    if (sitepack_has_connections()) {
        printf(
            '<button class="button" name="sitepack_push_selected" value="1">%s</button>',
            esc_html__('Push selected to a site', 'cargotide-copy-page-to-another-site')
        );
    }
    echo '</p>';
    echo '</form>';

    sitepack_list_built();
}

/**
 * The numbered pager under a list that can grow.
 *
 * @param int    $page  Current page, 1 based.
 * @param int    $pages Total pages.
 * @param int    $total Total rows.
 * @param string $type  Post type being listed, so paging keeps the filter.
 */
function sitepack_pager($page, $pages, $total, $type) {
    if ($pages < 2) { return; }

    $links = paginate_links([
        'base'      => esc_url_raw(sitepack_url(['ptype' => $type, 'paged' => '%#%'])),
        'format'    => '',
        'current'   => (int) $page,
        'total'     => (int) $pages,
        'type'      => 'array',
        'prev_text' => __('Previous', 'cargotide-copy-page-to-another-site'),
        'next_text' => __('Next', 'cargotide-copy-page-to-another-site'),
    ]);
    if (!$links) { return; }

    echo '<div class="cargotide-pager">';
    foreach ($links as $link) {
        echo wp_kses_post($link);
    }
    printf(
        '<span class="cargotide-pagecount">%s</span>',
        esc_html(sprintf(
            /* translators: 1: current page, 2: total pages, 3: total number of items. */
            __('Page %1$d of %2$d, %3$d items', 'cargotide-copy-page-to-another-site'),
            (int) $page,
            (int) $pages,
            (int) $total
        ))
    );
    echo '</div>';
}

/**
 * @param array $result Result of sitepack_build_package().
 */
function sitepack_export_success($result) {
    $dl = wp_nonce_url(sitepack_url(['sitepack_dl' => basename($result['zip'])]), 'sitepack_dl');

    echo '<div class="notice notice-success"><p><strong>'
       . esc_html__('Package built.', 'cargotide-copy-page-to-another-site') . '</strong> ';
    echo esc_html(sprintf(
        /* translators: 1: number of items, 2: number of images, 3: formatted file size. */
        __('%1$d item(s), %2$d image(s), %3$s of files.', 'cargotide-copy-page-to-another-site'),
        $result['items'],
        $result['media'],
        size_format($result['bytes'])
    ));
    echo ' <a class="button button-primary" href="' . esc_url($dl) . '">'
       . esc_html__('Download the zip', 'cargotide-copy-page-to-another-site') . '</a></p>';

    if (!empty($result['missing'])) {
        echo '<p><strong>' . esc_html(sprintf(
            /* translators: %d: number of files. */
            __('%d file(s) are referenced but missing from this site:', 'cargotide-copy-page-to-another-site'),
            count($result['missing'])
        )) . '</strong> '
        . esc_html(implode(', ', array_slice($result['missing'], 0, 6))) . '</p>';
    }
    echo '</div>';
}

/** Packages already built here, newest first. */
/**
 * Every built package, newest first.
 *
 * Returned rather than printed, because the Push tab needs the same list and a screen that
 * builds its own copy is a screen that will eventually disagree with this one.
 *
 * @return array<int,array{name:string,size:int,time:int,path:string}>
 */
function sitepack_built_packages() {
    $files = glob(sitepack_uploads_sub('packages') . '/*.zip');
    $files = $files ? $files : [];
    usort($files, static function ($a, $b) { return filemtime($b) <=> filemtime($a); });

    $out = [];
    foreach ($files as $f) {
        $out[] = [
            'name' => basename($f),
            'size' => (int) filesize($f),
            'time' => (int) filemtime($f),
            'path' => $f,
        ];
    }
    return $out;
}

function sitepack_list_built() {
    $files = array_column(sitepack_built_packages(), 'path');
    if (!$files) { return; }

    echo '<div class="shorezella-card">';
    echo '<h2>' . esc_html__('Built packages', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<p class="cargotide-intro">'
       . esc_html__('Packages built here, newest first. They are a few megabytes each, so delete one once it has been uploaded on the other side.', 'cargotide-copy-page-to-another-site')
       . '</p>';
    echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
    echo '<th>' . esc_html__('File', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Size', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Built', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Actions', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($files as $f) {
        $dl = wp_nonce_url(sitepack_url(['sitepack_dl' => basename($f)]), 'sitepack_dl');
        echo '<tr><td><code>' . esc_html(basename($f)) . '</code></td>';
        echo '<td>' . esc_html(size_format(filesize($f))) . '</td>';
        echo '<td>' . esc_html(gmdate('Y-m-d H:i', filemtime($f))) . '</td>';

        /* Both actions are the same small pill, so a column of them lines up. */
        echo '<td><div class="cargotide-rowactions">';
        echo '<a class="button button-small button-primary" href="' . esc_url($dl) . '">'
           . esc_html__('Download', 'cargotide-copy-page-to-another-site') . '</a>';
        echo '<form method="post" class="cargotide-inline">';
        wp_nonce_field('sitepack');
        echo '<button class="button button-small" name="sitepack_rm" value="'
           . esc_attr(basename($f)) . '" data-cargotide-confirm="delete">'
           . esc_html__('Delete', 'cargotide-copy-page-to-another-site') . '</button></form>';
        echo '</div></td></tr>';
    }
    echo '</tbody></table></div></div>';
}

/* ------------------------------------------------------------------ import */

function sitepack_tab_import() {
    $incoming = sitepack_uploads_sub('incoming');

    $just_uploaded = '';
    $upload_notice = null;
    if (isset($_POST['sitepack_upload'])) {
        check_admin_referer('sitepack');
        $r = sitepack_handle_upload($incoming);
        if (is_wp_error($r)) {
            $upload_notice = ['error', $r->get_error_message()];
        } else {
            $upload_notice = ['success', $r['message']];
            $just_uploaded = $r['folder'];
        }
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
    $pick = isset($_REQUEST['pkg']) ? basename(sanitize_file_name(wp_unslash($_REQUEST['pkg']))) : '';

    /* Show the dry run for what was just uploaded, rather than making someone hunt for it in
       the list. Uploading a package and being told nothing about it is a dead end. */
    if (!$pick && $just_uploaded) { $pick = $just_uploaded; }
    $dir  = $pick ? $incoming . '/' . $pick : '';

    $applied = null;
    if ($dir && is_dir($dir) && isset($_POST['sitepack_apply'])) {
        check_admin_referer('sitepack');
        $applied = sitepack_apply($dir);
    }

    /* ---- upload ---- */
    echo '<form method="post" enctype="multipart/form-data">';
    wp_nonce_field('sitepack');
    echo '<input type="hidden" name="tab" value="import">';

    echo '<h2>' . esc_html__('Import a package', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<p class="cargotide-intro">'
       . esc_html__('Upload a package built on the other site, read the dry run, then apply it. The dry run is produced by the same code that does the work, so it cannot disagree with the result.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    if ($upload_notice) {
        sitepack_add_notice($upload_notice[0], $upload_notice[1]);
    }

    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="sitepack_pkg">'
       . esc_html__('Package file', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('Select a .zip file that CargoTide created on another site.', 'cargotide-copy-page-to-another-site'),
        __('The file is verified first, and you will see a full list of what would change before anything is saved. It is never added to your Media library.', 'cargotide-copy-page-to-another-site'),
        __('Example: cargotide-page-pricing-20261008-101500.zip', 'cargotide-copy-page-to-another-site'),
    ]);
    echo '<input type="file" name="sitepack_pkg" id="sitepack_pkg" accept=".zip"> ';
    echo '<button class="button button-primary" name="sitepack_upload" value="1">'
       . esc_html__('Upload package', 'cargotide-copy-page-to-another-site') . '</button>';
    echo '</td></tr></table></form>';

    /* Only folders that actually hold a package.

       `incoming/` is not exclusively uploads. A push that is still in flight writes
       `push-<id>` here, holding its chunks and, once the far side has asked for the dry
       run, `package.zip` and an extracted `package/` one level down. Pro's pull writes
       `pull-<id>` the same way. Neither has a manifest at its own top level, so listing
       every directory put them in this table offering a "Read the dry run" that could
       only ever answer "This does not look like a CargoTide package: no readable
       manifest." The precondition for the row's one action is the right filter for the
       row, which also covers an upload whose extraction died halfway.

       A transfer that has not been applied is correctly invisible here: nothing has
       changed on this site yet, which is why the Activity log only records a push on
       apply. */
    $pkgs = array_filter((array) glob($incoming . '/*'), static function ($d) {
        return is_dir($d) && is_file($d . '/manifest.json');
    });
    usort($pkgs, static function ($a, $b) { return filemtime($b) <=> filemtime($a); });

    if (!$pkgs) {
        echo '<div class="shorezella-card">';
        echo '<h2>' . esc_html__('Uploaded packages', 'cargotide-copy-page-to-another-site') . '</h2>';
        sitepack_empty_state(__('Nothing uploaded yet. Zella is standing by at the dock.', 'cargotide-copy-page-to-another-site'));
        echo '</div>';
        return;
    }

    /* ---- what has been uploaded ---- */
    echo '<div class="shorezella-card">';
    echo '<h2>' . esc_html__('Uploaded packages', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
    echo '<th>' . esc_html__('Package', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Uploaded', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th class="cargotide-state">' . esc_html__('Status', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '<th>' . esc_html__('Actions', 'cargotide-copy-page-to-another-site') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($pkgs as $pdir) {
        $n = basename($pdir);
        printf(
            '<tr><td><strong>%s</strong></td><td>%s</td>',
            esc_html($n),
            esc_html(gmdate('Y-m-d H:i', filemtime($pdir)))
        );
        printf(
            '<td class="cargotide-state %s">%s</td>',
            $n === $pick ? 'is-ok' : 'is-idle',
            esc_html($n === $pick ? __('Dry run shown below', 'cargotide-copy-page-to-another-site') : '-')
        );
        printf(
            '<td><div class="cargotide-rowactions"><a class="button button-small%s" href="%s">%s</a></div></td></tr>',
            $n === $pick ? ' button-primary' : '',
            esc_url(sitepack_url(['tab' => 'import', 'pkg' => $n])),
            esc_html__('Read the dry run', 'cargotide-copy-page-to-another-site')
        );
    }
    echo '</tbody></table></div></div>';

    if (null !== $applied) {
        echo '<div class="shorezella-card">';
        echo '<h2>' . esc_html__('Result', 'cargotide-copy-page-to-another-site') . '</h2>';
        if (is_wp_error($applied)) {
            sitepack_notice('error', $applied->get_error_message());
        } else {
            echo '<pre class="cargotide-log">' . esc_html(implode("\n", $applied)) . '</pre>';
        }
        echo '</div>';
    }

    if (!$dir || !is_dir($dir)) { return; }

    $plan = sitepack_plan($dir);
    if (is_wp_error($plan)) {
        echo '<div class="shorezella-card">';
        sitepack_notice('error', $plan->get_error_message());
        echo '</div>';
        return;
    }

    /* ---- the dry run ---- */
    echo '<form method="post">';
    wp_nonce_field('sitepack');
    echo '<input type="hidden" name="tab" value="import">';
    echo '<input type="hidden" name="pkg" value="' . esc_attr($pick) . '">';

    echo '<h2>' . esc_html(sprintf(
        /* translators: %s: package folder name. */
        __('Dry run: %s', 'cargotide-copy-page-to-another-site'),
        $pick
    )) . '</h2>';

    echo '<p class="cargotide-intro">' . esc_html(sprintf(
        /* translators: 1: site address, 2: date it was built. */
        __('Built on %1$s at %2$s. Nothing on this site has changed yet.', 'cargotide-copy-page-to-another-site'),
        $plan['manifest']['source'],
        $plan['manifest']['created']
    )) . '</p>';

    foreach ($plan['warnings'] as $w) {
        sitepack_notice('warning', $w);
    }

    sitepack_plan_table(
        __('Content', 'cargotide-copy-page-to-another-site'), $plan['items'], sitepack_plan_columns('items', $plan['items']));
    sitepack_plan_table(
        __('Images', 'cargotide-copy-page-to-another-site'), $plan['media'], sitepack_plan_columns('media', $plan['media']));
    sitepack_plan_table(
        __('Options', 'cargotide-copy-page-to-another-site'), $plan['options'], sitepack_plan_columns('options', $plan['options']));

    echo '<p class="cargotide-actions">';
    echo '<button class="button button-primary" name="sitepack_apply" value="1" '
       . 'data-cargotide-confirm="apply">'
       . esc_html__('Apply package', 'cargotide-copy-page-to-another-site') . '</button></p>';
    echo '</form>';
}

/**
 * The columns one section of a dry run is shown with.
 *
 * Both dry runs read this: the Import tab's, built from a package sitting on this site, and
 * the Push tab's, built from the far site's answer. They are reports of the same structure and
 * a reader comparing them should not have to work out which one left something out.
 *
 * The id columns are the one place where sharing them went wrong. Every plan is computed by
 * the site that will RECEIVE the package, so `id` is always the sending site's number and
 * `id_here` the receiving site's. On the Import tab you are standing on the receiving site and
 * "Id there / Id here" reads correctly. On the Push tab you are standing on the SENDING site,
 * where "there" naturally means the far site, and the two columns read exactly backwards. So
 * the labels name the sites instead of using here and there, and $remote carries the
 * destination's name whenever the caller is the Push tab.
 *
 * `conflict` is Pro's column and is listed only when the rows actually carry it, which is the
 * one piece of this that cannot be decided in advance: the plan may have been produced on a
 * site running Pro and shown on one that is not.
 *
 * @param string           $section items, media or options.
 * @param array<int,array> $rows    The rows about to be shown.
 * @param string           $remote  Destination site's name, when this is the Push tab.
 * @return array<string,string> Column key => label.
 */
function sitepack_plan_columns($section, $rows = [], $remote = '') {
    $cols = [];

    if ('' !== (string) $remote) {
        $sender   = __('Id on this site', 'cargotide-copy-page-to-another-site');
        /* translators: %s: the destination site's name. */
        $receiver = sprintf(__('Id on %s', 'cargotide-copy-page-to-another-site'), $remote);
    } else {
        $sender   = __('Id in the package', 'cargotide-copy-page-to-another-site');
        $receiver = __('Id on this site', 'cargotide-copy-page-to-another-site');
    }

    if ('items' === $section) {
        $cols = [
            'id'      => $sender,
            'id_here' => $receiver,
            'type'    => __('Type', 'cargotide-copy-page-to-another-site'),
            'title'   => __('Title', 'cargotide-copy-page-to-another-site'),
            'action'  => __('Action', 'cargotide-copy-page-to-another-site'),
            'matched' => __('Why', 'cargotide-copy-page-to-another-site'),
            'address' => __('Address', 'cargotide-copy-page-to-another-site'),
            'status'  => __('Status afterwards', 'cargotide-copy-page-to-another-site'),
            'date'    => __('Date', 'cargotide-copy-page-to-another-site'),
            'carried' => __('Carried', 'cargotide-copy-page-to-another-site'),
            'meta'    => __('Custom fields', 'cargotide-copy-page-to-another-site'),
        ];
    } elseif ('media' === $section) {
        $cols = [
            'id'       => $sender,
            'id_state' => $receiver,
            'file'     => __('File', 'cargotide-copy-page-to-another-site'),
            'state'    => __('Contents', 'cargotide-copy-page-to-another-site'),
        ];
    } elseif ('options' === $section) {
        $cols = [
            'name'  => __('Option', 'cargotide-copy-page-to-another-site'),
            'state' => __('State', 'cargotide-copy-page-to-another-site'),
        ];
    }

    foreach ((array) $rows as $row) {
        if (is_array($row) && array_key_exists('conflict', $row)) {
            $cols['conflict'] = __('Already here', 'cargotide-copy-page-to-another-site');
            break;
        }
    }

    return $cols;
}

/**
 * @param string               $title Section heading.
 * @param array<int,array>     $rows  Rows.
 * @param array<string,string> $cols  Column key => label.
 */
function sitepack_plan_table($title, $rows, $cols) {
    if (!$rows) { return; }

    echo '<h3>' . esc_html($title) . ' (' . (int) count($rows) . ')</h3>';
    echo '<div class="cargotide-scroll"><table class="widefat striped"><thead><tr>';
    foreach ($cols as $label) { echo '<th>' . esc_html($label) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr>';
        foreach (array_keys($cols) as $k) {
            /* The outcome columns carry a full sentence, so they get their own wrapping
               cell rather than widening the table until the page scrolls sideways. */
            $class = in_array(
                $k,
                ['state', 'action', 'id_state', 'id_here', 'matched', 'status', 'address', 'date'],
                true
            ) ? 'cargotide-state' : '';
            printf(
                '<td class="%s">%s</td>',
                esc_attr($class),
                esc_html((string) (isset($r[$k]) ? $r[$k] : ''))
            );
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * Take the uploaded package and extract it.
 *
 * Goes through wp_handle_upload() rather than move_uploaded_file(): core already proves the file
 * arrived with this request, enforces the mime type and picks a safe unique name, and the review
 * tooling forbids the raw call. The upload is then handed to core's unzip_file(), which uses the
 * zip extension when it is present and the bundled library when it is not.
 *
 * The nonce for this request is verified by sitepack_tab_import() before it calls this.
 *
 * @param string $incoming Destination folder.
 * @return array{message:string,folder:string}|WP_Error
 */
function sitepack_handle_upload($incoming) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by the caller.
    if (empty($_FILES['sitepack_pkg']) || !isset($_FILES['sitepack_pkg']['name'])) {
        return new WP_Error('sitepack_upload', __('No file chosen.', 'cargotide-copy-page-to-another-site'));
    }
    $name = sanitize_file_name(wp_unslash($_FILES['sitepack_pkg']['name']));
    // phpcs:enable

    if ('zip' !== strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
        return new WP_Error('sitepack_upload', __('That is not a .zip file.', 'cargotide-copy-page-to-another-site'));
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';

    /* Keep the package out of the media library: it is a transfer file, not a media item. */
    $moved = wp_handle_upload(
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
        $_FILES['sitepack_pkg'],
        [
            'test_form' => false,
            'action'    => 'sitepack_upload',
            'mimes'     => ['zip' => 'application/zip'],
            'upload_error_handler' => static function ($file, $message) {
                return ['error' => $message];
            },
        ]
    );

    if (!empty($moved['error'])) {
        return new WP_Error('sitepack_upload', $moved['error']);
    }
    if (empty($moved['file'])) {
        return new WP_Error('sitepack_upload', __('Could not save the upload.', 'cargotide-copy-page-to-another-site'));
    }

    $dest = $incoming . '/' . preg_replace('/\.zip$/i', '', $name);
    WP_Filesystem();
    $r = unzip_file($moved['file'], $dest);
    wp_delete_file($moved['file']);

    if (is_wp_error($r)) {
        sitepack_rmdir($dest);
        /* translators: %s: error message. */
        return new WP_Error('sitepack_upload', sprintf(__('Unzip failed: %s', 'cargotide-copy-page-to-another-site'), $r->get_error_message()));
    }

    if (!is_file($dest . '/manifest.json')) {
        sitepack_rmdir($dest);
        return new WP_Error('sitepack_upload', __('That zip is not a CargoTide package: it has no manifest.', 'cargotide-copy-page-to-another-site'));
    }

    return [
        /* translators: %s: folder name. */
        'message' => sprintf(__('Uploaded and extracted to %s. The dry run is below.', 'cargotide-copy-page-to-another-site'), basename($dest)),
        'folder'  => basename($dest),
    ];
}

/* ------------------------------------------------------------------ settings */

function sitepack_tab_settings() {
    /* Writing settings needs more than opening the screen. An add-on can delegate PUSHING to
       an editor, and this tab decides what this site accepts from other sites, so it keeps its
       own capability rather than riding on the one that opened the page. */
    $may_write = current_user_can(sitepack_settings_cap());

    /* ANY submit on this form saves it, not only the Save button. The pairing key buttons
       sit inside the same form, so gating the save on the Save button's own name meant that
       pressing Generate silently discarded everything you had just changed, including the
       "Accept pushes" toggle you almost certainly came here to set. Measured: tick the toggle,
       press Generate, the tick is gone and nothing says so. */
    if ($may_write && isset($_POST['sitepack_settings_form'])) {
        check_admin_referer('sitepack');

        update_option('sitepack_post_types', sitepack_sanitize_value(
            isset($_POST['post_types']) ? array_map('sanitize_key', (array) wp_unslash($_POST['post_types'])) : [], 'list'));

        update_option('sitepack_options_map', sitepack_parse_map(
            isset($_POST['options_map']) ? sanitize_textarea_field(wp_unslash($_POST['options_map'])) : ''));

        update_option('sitepack_protected_options', sitepack_parse_lines(
            isset($_POST['protected_options']) ? sanitize_textarea_field(wp_unslash($_POST['protected_options'])) : ''));

        update_option('sitepack_extra_meta_deny', sitepack_parse_lines(
            isset($_POST['extra_meta_deny']) ? sanitize_textarea_field(wp_unslash($_POST['extra_meta_deny'])) : ''));

        update_option('sitepack_delete_data_on_uninstall', !empty($_POST['delete_data']));

        update_option('sitepack_on_exists', sitepack_sanitize_value(
            isset($_POST['on_exists']) ? sanitize_key(wp_unslash($_POST['on_exists'])) : '', 'choice'));

        update_option('sitepack_update_status', sitepack_sanitize_value(
            isset($_POST['update_status']) ? sanitize_key(wp_unslash($_POST['update_status'])) : '', 'choice'));

        update_option('sitepack_update_slug', sitepack_sanitize_value(
            isset($_POST['update_slug']) ? sanitize_key(wp_unslash($_POST['update_slug'])) : '', 'choice'));

        update_option('sitepack_update_date', sitepack_sanitize_value(
            isset($_POST['update_date']) ? sanitize_key(wp_unslash($_POST['update_date'])) : '', 'choice'));

        update_option('sitepack_new_id_content', sitepack_sanitize_value(
            isset($_POST['new_id_content']) ? sanitize_key(wp_unslash($_POST['new_id_content'])) : '', 'choice'));

        update_option('sitepack_new_id_media', sitepack_sanitize_value(
            isset($_POST['new_id_media']) ? sanitize_key(wp_unslash($_POST['new_id_media'])) : '', 'choice'));

        update_option('sitepack_new_terms', sitepack_sanitize_value(
            isset($_POST['new_terms']) ? sanitize_key(wp_unslash($_POST['new_terms'])) : '', 'choice'));

        update_option('sitepack_receive_enabled', !empty($_POST['receive_enabled']), false);

        update_option('sitepack_receive_from', sitepack_sanitize_value(
            preg_split('/[\r\n,]+/', isset($_POST['receive_from'])
                ? sanitize_textarea_field(wp_unslash($_POST['receive_from'])) : ''), 'urls'), false);

        $saved = __('Settings saved.', 'cargotide-copy-page-to-another-site');
        sitepack_add_notice('success', $saved);
    }

    /* Only the hash is stored, and the plaintext is held NOWHERE: it lives in this one
       response and then it is gone, exactly as a WordPress application password does. It is
       safe to be that strict because the Generate button is inside the settings form and
       submits it, so everything on this screen is already saved by the time the key appears
       and there is no second save for it to be lost to. */
    $fresh_key = '';
    $just_made = false;
    if ($may_write && isset($_POST['sitepack_new_key'])) {
        check_admin_referer('sitepack');
        $fresh_key = sitepack_receive_new_key();
        $just_made = true;
    }
    if ($may_write && isset($_POST['sitepack_revoke_key'])) {
        check_admin_referer('sitepack');
        sitepack_receive_revoke_key();
        $saved = __('Pairing key revoked. Any site holding it can no longer push here.', 'cargotide-copy-page-to-another-site');
        sitepack_add_notice('success', $saved);
    }
    /* A write that is refused has to say so. Without this the form posts, the page re-renders
       with nothing changed and nothing explained, which is indistinguishable from the screen
       being broken, and the person pressing the button has no way to tell the difference. */
    if (!$may_write
        && (isset($_POST['sitepack_settings_form'])
            || isset($_POST['sitepack_new_key'])
            || isset($_POST['sitepack_revoke_key']))) {
        sitepack_add_notice('error', __('Your account is not allowed to change what this site accepts, so nothing was saved.', 'cargotide-copy-page-to-another-site'));
    }

    if ($just_made) {
        sitepack_add_notice('success', __('A new pairing key was generated. It is at the top of this page. Copy it now: this is the only time it can be shown.', 'cargotide-copy-page-to-another-site'));
    }

    /* The key is a RESULT, so it goes at the top of the screen, which is this plugin's own
       rule for results (see sitepack_add_notice). It used to be the third row of the first
       table, where it is easy to press the button and see nothing you recognise as an answer.

       No form around it any more, and no "Done, hide it": there is nothing to dismiss, because
       the key is not stored anywhere to dismiss. Leaving this page is what hides it.

       `autofocus` on a read-only field that holds the whole value means a plain Ctrl+C works
       for anyone the Copy button fails, which on a plain-HTTP wp-admin is a real possibility:
       the modern clipboard API needs a secure context. */
    if ($fresh_key) {
        printf(
            '<div class="cargotide-reveal">'
            . '<p class="cargotide-reveal-head">'
            . '<span class="dashicons dashicons-admin-network" aria-hidden="true"></span>%1$s</p>'
            . '<div class="cargotide-reveal-row">'
            . '<input type="text" id="cargotide-pairing-key" class="cargotide-key" value="%2$s"'
            . ' readonly spellcheck="false" autofocus aria-label="%3$s">'
            . '<button type="button" class="button button-primary"'
            . ' data-cargotide-copy="cargotide-pairing-key">%4$s</button>'
            . '<span class="cargotide-copied" role="status" aria-live="polite"'
            . ' data-cargotide-copy-status></span>'
            . '</div>'
            . '<p class="cargotide-reveal-foot">%5$s</p>'
            . '</div>',
            esc_html__('Your pairing key. Paste it into the other site, under the connection you are adding there.', 'cargotide-copy-page-to-another-site'),
            esc_attr($fresh_key),
            esc_attr__('Pairing key', 'cargotide-copy-page-to-another-site'),
            esc_html__('Copy', 'cargotide-copy-page-to-another-site'),
            esc_html__('Copy it now. Only a hash of it is kept, so this is the only time it can be shown. Leave this page without copying it and you will need to generate another, which is no trouble: generating one replaces the last.', 'cargotide-copy-page-to-another-site')
        );
    }

    $chosen    = (array) sitepack_get_option('sitepack_post_types');
    $map       = (array) sitepack_get_option('sitepack_options_map');
    $protected = (array) sitepack_get_option('sitepack_protected_options');
    $deny      = (array) sitepack_get_option('sitepack_extra_meta_deny');

    $map_text = '';
    foreach ($map as $type => $names) {
        $map_text .= $type . ': ' . implode(', ', $names) . "\n";
    }

    echo '<form method="post" class="cargotide-settings">';
    wp_nonce_field('sitepack');
    echo '<input type="hidden" name="tab" value="settings">';
    /* What tells the handler above that this form was submitted, whichever button did it. */
    echo '<input type="hidden" name="sitepack_settings_form" value="1">';

    /* ---- receiving ------------------------------------------------------- */

    $receive = (bool) sitepack_get_option('sitepack_receive_enabled');
    $from    = (array) sitepack_get_option('sitepack_receive_from');
    $has_key = (bool) get_option('sitepack_receive_key_hash', '');

    echo '<h2>' . esc_html__('Receiving content from another site', 'cargotide-copy-page-to-another-site') . '</h2>';

    echo '<p class="cargotide-intro">'
       . esc_html__('Off by default. Switch this on only on the site you want to publish TO, and only if you push to it from somewhere else. It does nothing on the site you push from.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    echo '<table class="form-table" role="presentation">';

    echo '<tr><th scope="row">' . esc_html__('Accept pushes', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Allows another site to send content to this one.', 'cargotide-copy-page-to-another-site'),
        __('Turning this on does not expose your site. The sending site must still sign in with an application password or this site\'s pairing key, and anything that arrives waits for your approval before it is applied.', 'cargotide-copy-page-to-another-site'),
        __('Example: turn this on for your live site so that your staging site can publish to it.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_toggle_field('receive_enabled', $receive, __('Let another site push content here', 'cargotide-copy-page-to-another-site'));
    echo '</td></tr>';

    /* Both rows below do nothing at all while "Accept pushes" is off: an allow list has
       nothing to filter and a pairing key has nobody to let in. They are dimmed rather than
       hidden, so somebody who has never turned the toggle on can still READ what turning it
       on would give them. A hidden setting is one nobody discovers.

       Rendered here rather than left to the script, so the state is right with JavaScript
       off and there is no flash of enabled controls before the script runs. */
    /* The class NAME, not a built attribute. Escaping belongs at the point of output, and
       a variable that already contains `class="..."` cannot be escaped there without
       destroying it, so it would have to be trusted instead. */
    $gate = 'cargotide-gated' . ($receive ? '' : ' is-off');

    printf(
        '<tr class="%s"><th scope="row"><label for="receive_from">%s</label></th><td>',
        esc_attr($gate),
        esc_html__('Only from', 'cargotide-copy-page-to-another-site')
    );
    sitepack_tip([
        __('Optional. List the sites that you expect to receive content from, one address per line. Leave it blank to accept any site that signs in successfully.', 'cargotide-copy-page-to-another-site'),
        __('This is a safeguard against mistakes, such as pushing from the wrong site. It is not a security control, because the address can be faked.', 'cargotide-copy-page-to-another-site'),
        __('Example: https://staging.example.com', 'cargotide-copy-page-to-another-site'),
    ], true);
    printf(
        /* READONLY, never disabled. A disabled field is not submitted, so saving this screen
           with the toggle off would post no `receive_from` at all and the save handler would
           store an empty list, quietly wiping an allow list the operator spent time on. */
        '<textarea name="receive_from" id="receive_from" rows="3" class="large-text code" placeholder="%s"%s>%s</textarea>',
        esc_attr__('https://staging.example.com', 'cargotide-copy-page-to-another-site'),
        $receive ? '' : ' readonly aria-disabled="true"',
        esc_textarea(implode("\n", $from))
    );
    /* Always rendered, shown by CSS only while the row is gated, so flipping the toggle can
       reveal it without the script having to build a sentence that would then live in two
       places and drift. */
    printf('<p class="description cargotide-gate-note">%s</p>',
        esc_html__('Turn on Accept pushes to edit this. Nothing can reach this site until you do, so the list has nothing to filter.', 'cargotide-copy-page-to-another-site'));
    echo '</td></tr>';

    printf(
        '<tr class="%s"><th scope="row">%s</th><td>',
        esc_attr($gate),
        esc_html__('Pairing key', 'cargotide-copy-page-to-another-site')
    );
    sitepack_tip([
        __('An alternative way for another site to sign in here, for the small number of hosts where application passwords do not work. Most sites never need one.', 'cargotide-copy-page-to-another-site'),
        __('Generate the key on this site and copy it, then enter it on the sending site when you add this site as a connection there.', 'cargotide-copy-page-to-another-site'),
        __('Example: generate it here, then paste it on your staging site under Push to a site, Add a site.', 'cargotide-copy-page-to-another-site'),
    ]);

    if ($fresh_key) {
        printf(
            '<span class="cargotide-state is-ok">%s</span>',
            esc_html__('Your new key is in the panel at the top of this page. Copy it before you leave.', 'cargotide-copy-page-to-another-site')
        );
    } else {
        printf(
            '<span class="cargotide-state %s">%s</span>',
            $has_key ? 'is-ok' : 'is-idle',
            esc_html($has_key
                ? __('A pairing key exists. Only its hash is stored, so it cannot be shown again; generate a new one to replace it.', 'cargotide-copy-page-to-another-site')
                : __('No pairing key. You only need one if application passwords do not work on your host.', 'cargotide-copy-page-to-another-site'))
        );
    }

    echo '<p class="cargotide-actions">';
    /* Buttons CAN be disabled safely: they carry an action, not a stored value, so nothing
       is lost by their not being submitted. */
    $gated = $receive ? '' : 'disabled';
    printf(
        '<button class="button" name="sitepack_new_key" value="1" %s>%s</button>',
        esc_attr($gated),
        esc_html($has_key ? __('Generate a new key', 'cargotide-copy-page-to-another-site') : __('Generate a pairing key', 'cargotide-copy-page-to-another-site'))
    );
    if ($has_key) {
        printf(
            '<button class="button" name="sitepack_revoke_key" value="1" data-cargotide-confirm="revoke" %s>%s</button>',
            esc_attr($gated),
            esc_html__('Revoke the key', 'cargotide-copy-page-to-another-site')
        );
    }
    echo '</p></td></tr>';

    /**
     * Extra rows in the receiving section of the Settings tab.
     *
     * A rule about what THIS site accepts from another one belongs with the other rules about
     * that, not on a tab of its own. The hook fires inside the open <table>, so anything added
     * has to be a <tr>. Nothing in the free plugin hooks it.
     */
    do_action('sitepack_settings_receiving');

    echo '</table>';

    /* ---- content arriving here ------------------------------------------- */

    /* Its own section, not part of "Receiving", although it is the same half of the plugin.
       Receiving is about whether another site may write here at all, and it opens by saying it
       does nothing unless one does. These two are not conditional on that: they govern every
       package applied on this site, including one uploaded by hand on the Import tab with
       receiving switched off for good. */

    echo '<h2>' . esc_html__('Content that arrives here', 'cargotide-copy-page-to-another-site') . '</h2>';

    echo '<p class="cargotide-intro">'
       . esc_html__('These decide what happens to content already on this site when the same content arrives again. They apply to anything applied here, whether another site pushed it or you uploaded a package yourself on the Import tab.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    echo '<table class="form-table" role="presentation">';

    echo '<tr><th scope="row">' . esc_html__('When the content is already here', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('What should happen when content arrives that this site already has, for example a page you have pushed before.', 'cargotide-copy-page-to-another-site'),
        __('CargoTide works out that two pages are the same content either because it pushed this one here before, or because they are the same type and sit at the same web address. The dry run tells you which, for every item, before anything is written.', 'cargotide-copy-page-to-another-site'),
        __('Example: a staging site sends the About page every week. On "Update it" the live About page is refreshed in place and keeps its address. On "Skip it" it is never touched.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('on_exists', sitepack_get_option('sitepack_on_exists'), sitepack_on_exists_choices());
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Status after an update', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Whether an update may change whether the content is published on this site.', 'cargotide-copy-page-to-another-site'),
        __('This only applies to content that is already here. Something arriving for the first time always keeps the status it was sent with, because there is nothing here to keep.', 'cargotide-copy-page-to-another-site'),
        __('Example: your live About page is published and the staging copy is still a draft. On "Keep the status it already has here" the live page stays published. On "Use the status it was sent with" it becomes a draft, and visitors get a 404 until you publish it again.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('update_status', sitepack_get_option('sitepack_update_status'), sitepack_update_status_choices());
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Address after an update', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Whether an update may change the web address of content already on this site.', 'cargotide-copy-page-to-another-site'),
        __('This is the same accident as the status rule above, one step further on. A page renamed here for a reason is renamed back by the next push, and its old address starts redirecting to the new one.', 'cargotide-copy-page-to-another-site'),
        __('Example: your live page sits at /pricing/ and somebody renamed the staging copy to /plans/. On "Keep the address it has here" the live page stays at /pricing/.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('update_slug', sitepack_get_option('sitepack_update_slug'), sitepack_update_slug_choices());
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Date after an update', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Which date content carries once it has been updated.', 'cargotide-copy-page-to-another-site'),
        __('The date decides where a post sits in the blog, the feeds and the sitemap, so a staging copy drafted months ago can bury a page that is being republished today.', 'cargotide-copy-page-to-another-site'),
        __('This only applies to content already here. Something arriving for the first time keeps the date it was sent with, because there is nothing here to keep.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('update_date', sitepack_get_option('sitepack_update_date'), sitepack_update_date_choices());
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Id for content arriving for the first time', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Which id a page, post or other piece of content is given when it arrives here for the first time. Anything already here keeps the id it has.', 'cargotide-copy-page-to-another-site'),
        __('Nothing in CargoTide matches content by id, so this site can number its own content freely. Custom fields that name another post by id are repointed after everything has landed.', 'cargotide-copy-page-to-another-site'),
        __('Example: a page is 412 on the sending site and the next id here would be 3. On "The next free id" it is created as 3. On "The same id" it is created as 412 and this site never uses 3 to 411.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('new_id_content', sitepack_get_option('sitepack_new_id_content'), sitepack_new_id_choices(false));
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Id for images arriving for the first time', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Which id an image is given when it arrives here for the first time.', 'cargotide-copy-page-to-another-site'),
        __('An image id is embedded in page builder content. Keeping it means nothing has to be rewritten; renumbering means every reference to it is rewritten on arrival.', 'cargotide-copy-page-to-another-site'),
        __('An image already here is matched and refreshed in place, keeping the id it has.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('new_id_media', sitepack_get_option('sitepack_new_id_media'), sitepack_new_id_choices(true));
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Categories and tags that are not here yet', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('What to do with a category, tag or other term the arriving content uses that this site does not have.', 'cargotide-copy-page-to-another-site'),
        __('A term already here is matched by its slug and reused either way, and a missing branch of a hierarchy is rebuilt in the right shape rather than flattened.', 'cargotide-copy-page-to-another-site'),
        __('Example: an agency pushing to a client site rarely wants the staging site\'s working categories created on the client\'s live site.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_radio_field('new_terms', sitepack_get_option('sitepack_new_terms'), sitepack_new_terms_choices());
    echo '</td></tr>';

    /**
     * Extra rules about content arriving on this site.
     *
     * Fires inside the open <table>, so anything added has to be a <tr>. Nothing in the free
     * plugin hooks it; the add-on's conflict rule belongs here rather than on a tab of its own.
     */
    do_action('sitepack_settings_arrival');

    echo '</table>';

    /* ---- what to list ---------------------------------------------------- */

    echo '<h2>' . esc_html__('What to list', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<table class="form-table" role="presentation"><tr><th scope="row">'
       . esc_html__('Content types', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Select which kinds of content you want to move between sites. Only the types you check are listed on the Export tab and receive a "Push to site" link when you hover over them.', 'cargotide-copy-page-to-another-site'),
        __('Leave every box unchecked to list all available types.', 'cargotide-copy-page-to-another-site'),
        __('Example: check Pages and Posts to keep products and orders out of the Export list.', 'cargotide-copy-page-to-another-site'),
    ], true);
    /* The boxes sit in their own block beside the marker, so the columns line up instead of
       the first row starting where the marker ended. */
    echo '<div class="cargotide-typegrid">';
    foreach (sitepack_candidate_types() as $name => $label) {
        printf(
            '<label class="cargotide-type"><input type="checkbox" name="post_types[]" value="%s"%s> %s</label>',
            esc_attr($name),
            checked(in_array($name, $chosen, true), true, false),
            esc_html($label)
        );
    }
    echo '</div></td></tr></table>';

    /* ---- options --------------------------------------------------------- */

    echo '<h2>' . esc_html__('Site options that travel with content', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<table class="form-table" role="presentation">';

    echo '<tr><th scope="row"><label for="cargotide-map">'
       . esc_html__('Options each type needs', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('Most sites leave this blank.', 'cargotide-copy-page-to-another-site'),
        __('Some themes store part of a page\'s appearance in a site setting rather than on the page itself. Without that setting, the page arrives on the other site looking wrong. List those settings here, one content type per line.', 'cargotide-copy-page-to-another-site'),
        __('The receiving site must list the same names in its own copy of this field, otherwise it will refuse them.', 'cargotide-copy-page-to-another-site'),
        __('Example: page: my_theme_accent_color', 'cargotide-copy-page-to-another-site'),
    ], true);
    printf('<textarea id="cargotide-map" name="options_map" rows="4" placeholder="%s">%s</textarea>',
        /* translators: an example of the one-per-line format, shown inside the empty field. */
        esc_attr__("page: blogname, blogdescription\npost: my_theme_accent_colour", 'cargotide-copy-page-to-another-site'),
        esc_textarea(trim($map_text)));
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="cargotide-protected">'
       . esc_html__('Options to never overwrite', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('Settings that this site always keeps, no matter what a package contains. Enter one name per line.', 'cargotide-copy-page-to-another-site'),
        __('Use it for anything that belongs only to this site, such as license keys, payment credentials, or a record of what has happened here.', 'cargotide-copy-page-to-another-site'),
        __('Example: edd_settings', 'cargotide-copy-page-to-another-site'),
    ], true);
    printf('<textarea id="cargotide-protected" name="protected_options" rows="3" placeholder="%s">%s</textarea>',
        /* translators: an example of the one-name-per-line format, shown inside the empty field. */
        esc_attr__("my_plugin_activity_log\nmy_local_api_key", 'cargotide-copy-page-to-another-site'),
        esc_textarea(implode("\n", $protected)));
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="cargotide-deny">'
       . esc_html__('Extra custom fields to never copy', 'cargotide-copy-page-to-another-site') . '</label></th><td>';
    sitepack_tip([
        __('Custom fields that should never travel between sites. Enter one field name per line. Store sales and earnings figures are already protected.', 'cargotide-copy-page-to-another-site'),
        __('Use it for values that are only true on one site, such as a view counter or an ID cached from another service. A field listed here is also left untouched on the receiving site, rather than being replaced by the package.', 'cargotide-copy-page-to-another-site'),
        __('Example: _my_view_counter', 'cargotide-copy-page-to-another-site'),
    ], true);
    printf('<textarea id="cargotide-deny" name="extra_meta_deny" rows="3" placeholder="%s">%s</textarea>',
        /* translators: an example of the one-key-per-line format, shown inside the empty field. */
        esc_attr__("_my_view_counter\n_my_local_cache", 'cargotide-copy-page-to-another-site'),
        esc_textarea(implode("\n", $deny)));
    echo '</td></tr>';

    echo '</table>';

    /* ---- housekeeping ---------------------------------------------------- */

    echo '<h2>' . esc_html__('Housekeeping', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<table class="form-table" role="presentation"><tr><th scope="row">'
       . esc_html__('On delete', 'cargotide-copy-page-to-another-site') . '</th><td>';
    sitepack_tip([
        __('Off unless you turn it on. It tells CargoTide to remove its own settings and package files if you ever delete the plugin.', 'cargotide-copy-page-to-another-site'),
        __('Pages, posts, and images that it has already imported are never affected.', 'cargotide-copy-page-to-another-site'),
        __('Example: leave this off if you may reinstall CargoTide later and want to keep your saved sites.', 'cargotide-copy-page-to-another-site'),
    ]);
    sitepack_toggle_field(
        'delete_data',
        (bool) sitepack_get_option('sitepack_delete_data_on_uninstall'),
        __('Delete this plugin\'s own data on uninstall', 'cargotide-copy-page-to-another-site')
    );
    echo '</td></tr></table>';

    echo '<p class="cargotide-actions"><button class="button button-primary" name="sitepack_save" value="1">'
       . esc_html__('Save settings', 'cargotide-copy-page-to-another-site') . '</button></p></form>';
}
