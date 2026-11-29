<?php
/**
 * "Push to a site" where people actually look for it: on the content itself.
 *
 * The first version of the push tab could only send a package that had already been built on the
 * Export tab. That is the wrong order of operations for the common case. Someone finishes a page
 * and wants it on the live site; they are looking at the page, not at a list of zip files, and
 * asking them to go and build an intermediate artefact first is asking them to learn the
 * plugin's internals in order to use it.
 *
 * So there are now three ways in, all landing in the same place:
 *
 *   Row action     hover a post, page, product or doc, click "Push to site"
 *   Bulk action    tick several, choose "Push to a site" from the bulk menu
 *   Export tab     tick several, press "Push to a site" instead of "Build package"
 *
 * None of them build a package up front. The selection is carried to the Push tab, which shows
 * what is about to travel and to where, and the package is built at the moment the push starts.
 * A package file is still produced and still listed on the Export tab, so nothing about the
 * manual route changes; it is just no longer a step you have to know about.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Whether this post type may be pushed, using the same list the export screen offers.
 *
 * Reading one list rather than two means a type can never appear in a row action and then be
 * refused by the screen it links to.
 *
 * @param string $post_type Post type name.
 * @return bool
 */
function sitepack_pushable($post_type) {
    return array_key_exists($post_type, sitepack_export_types());
}

/**
 * Whether this site has anywhere to push to. No connections, no row action.
 *
 * @return bool
 */
function sitepack_has_connections() {
    return (bool) sitepack_connections();
}

/**
 * The Push tab, preloaded with a selection.
 *
 * Built raw, NOT through wp_nonce_url(), which runs its result through esc_html(). That is
 * right for an href, where the browser decodes the entity back, and wrong for a Location
 * header, where `&amp;tab=push` arrives as a parameter literally called `amp;tab` and the
 * selection is silently dropped. Every HTML use below wraps this in esc_url() as usual.
 *
 * @param int[] $ids Post ids.
 * @return string
 */
function sitepack_push_link($ids) {
    return add_query_arg(
        '_wpnonce',
        wp_create_nonce('sitepack_push_items'),
        sitepack_url(['tab' => 'push', 'items' => implode(',', array_map('intval', (array) $ids))])
    );
}

/* ------------------------------------------------------------- row action */

$sitepack_row_action = static function ($actions, $post) {
    if (!current_user_can(sitepack_admin_cap()) || !sitepack_pushable($post->post_type)) {
        return $actions;
    }
    if (!sitepack_has_connections()) {
        return $actions;
    }
    $actions['sitepack_push'] = sprintf(
        '<a href="%s" aria-label="%s">%s</a>',
        esc_url(sitepack_push_link([$post->ID])),
        /* translators: %s: post title. */
        esc_attr(sprintf(__('Push "%s" to another site', 'cargotide-copy-page-to-another-site'), get_the_title($post))),
        esc_html__('Push to site', 'cargotide-copy-page-to-another-site')
    );
    return $actions;
};
add_filter('post_row_actions', $sitepack_row_action, 10, 2);
add_filter('page_row_actions', $sitepack_row_action, 10, 2);

/* ------------------------------------------------------------ bulk action */

/**
 * Register the bulk action on every listed type.
 *
 * Hooked late on admin_init so every custom post type has registered by the time the list is
 * read; on plugins_loaded the CPTs a site adds do not exist yet and the menu is silently short.
 */
add_action('admin_init', function () {
    if (!current_user_can(sitepack_admin_cap())) { return; }

    foreach (array_keys(sitepack_export_types()) as $type) {
        add_filter('bulk_actions-edit-' . $type, static function ($actions) {
            if (sitepack_has_connections()) {
                $actions['sitepack_push'] = __('Push to a site', 'cargotide-copy-page-to-another-site');
            }
            return $actions;
        });

        add_filter('handle_bulk_actions-edit-' . $type, static function ($redirect, $doaction, $ids) {
            if ('sitepack_push' !== $doaction || !current_user_can(sitepack_admin_cap())) {
                return $redirect;
            }
            /* Straight to the push screen with the selection, rather than back to the list with
               a notice. The person asked to push; do not make them find the tab. */
            wp_safe_redirect(sitepack_push_link($ids));
            exit;
        }, 10, 3);
    }
}, 20);

/* ------------------------------------------------------- the edit screen */

/**
 * The same action in the Publish box, for someone who is already inside the editor.
 *
 * Classic editor only. The block editor's own sidebar is React and cannot be extended from PHP,
 * so rather than injecting something that half works there, the row and bulk actions cover it.
 */
add_action('post_submitbox_misc_actions', function ($post) {
    if (!current_user_can(sitepack_admin_cap()) || !sitepack_pushable($post->post_type)) { return; }
    if (!sitepack_has_connections() || 'auto-draft' === $post->post_status) { return; }

    printf(
        '<div class="misc-pub-section cargotide-pub"><span class="dashicons dashicons-upload"></span> <a href="%s">%s</a></div>',
        esc_url(sitepack_push_link([$post->ID])),
        esc_html__('Push to another site', 'cargotide-copy-page-to-another-site')
    );
});

/**
 * Read and validate a selection arriving from any of the three entry points.
 *
 * @return int[] Post ids that exist and may be pushed.
 */
function sitepack_requested_items() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
    if (empty($_REQUEST['items'])) { return []; }
    check_admin_referer('sitepack_push_items');

    $raw = sanitize_text_field(wp_unslash($_REQUEST['items']));
    $out = [];
    foreach (explode(',', $raw) as $id) {
        $id   = (int) $id;
        $post = $id ? get_post($id) : null;
        if ($post && sitepack_pushable($post->post_type) && current_user_can('edit_post', $id)) {
            $out[] = $id;
        }
    }
    return array_values(array_unique($out));
}
