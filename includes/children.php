<?php
/**
 * Content that cannot travel on its own: child posts, and the parent link that ties them.
 *
 * Some content is not one post. A WooCommerce variable product is a `product` row plus one
 * hidden `product_variation` row per variation, joined by `post_parent`. Packaging only the
 * row the user ticked delivers a product with no variations, which on a shop means a product
 * nobody can buy. It arrives looking fine, which is the worst kind of broken.
 *
 * Two things are needed and both are general rather than WooCommerce specific:
 *
 *   1. A ticked post has to drag its children along. Children are deliberately NOT offered as
 *      separate rows on the export screen: a variation on its own is meaningless, and listing
 *      hidden plumbing next to real content is how an export screen becomes unreadable.
 *   2. `post_parent` is a post id, and two sites number their content independently. Copied
 *      verbatim it points at whatever unrelated post happens to hold that id on the other
 *      side. So the parent travels as its UID, the same stable identity the plugin already
 *      uses to decide update-or-create, and the id is resolved on arrival.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Which post types are carried along by a parent rather than chosen on their own.
 *
 * Empty by default. `includes/commerce.php` registers WooCommerce variations when WooCommerce
 * is actually present, and anything else can be added through the filter.
 *
 * @return array<string,string[]> Parent post type => child post types.
 */
function sitepack_child_types() {
    /**
     * Filter the parent to child content type map.
     *
     * A child type listed here is never offered on the export screen and is never packaged on
     * its own. It is collected whenever its parent is, and its `post_parent` is rewritten to
     * point at the parent's new id on the receiving site.
     *
     * @param array<string,string[]> $map Parent post type => child post types.
     */
    return (array) apply_filters('sitepack_child_types', []);
}

/**
 * Every post type that is somebody's child.
 *
 * @return string[]
 */
function sitepack_all_child_types() {
    $out = [];
    foreach (sitepack_child_types() as $children) {
        $out = array_merge($out, (array) $children);
    }
    return array_values(array_unique($out));
}

/**
 * The children one post drags along with it.
 *
 * Ordered by menu_order then id so a package built twice from an unchanged site is identical,
 * which matters because the dry run compares packages.
 *
 * @param int $post_id Post id.
 * @return int[]
 */
function sitepack_child_ids($post_id) {
    $parent = get_post($post_id);
    if (!$parent) { return []; }

    $map = sitepack_child_types();
    if (empty($map[$parent->post_type])) { return []; }

    $ids = get_posts([
        'post_type'        => (array) $map[$parent->post_type],
        'post_parent'      => (int) $post_id,
        'post_status'      => 'any',
        'numberposts'      => -1,
        'orderby'          => ['menu_order' => 'ASC', 'ID' => 'ASC'],
        'fields'           => 'ids',
        'suppress_filters' => false,
    ]);

    /**
     * Filter the children packaged with a post.
     *
     * @param int[] $ids     Child post ids.
     * @param int   $post_id The parent post id.
     */
    return array_map('intval', (array) apply_filters('sitepack_child_ids', $ids, $post_id));
}

/**
 * Expand a chosen set of posts to include everything that has to travel with it.
 *
 * Parents stay ahead of their own children, because the receiving site has to create a parent
 * before anything can point at it.
 *
 * @param int[] $ids Chosen post ids.
 * @return int[]
 */
function sitepack_expand_children(array $ids) {
    $out = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        if ($id <= 0) { continue; }
        $out[] = $id;
        foreach (sitepack_child_ids($id) as $child) { $out[] = $child; }
    }
    return array_values(array_unique($out));
}

/**
 * How many children a post carries, for the export list and the dry run.
 *
 * Cached per request: the listing asks once per row.
 *
 * @param int $post_id Post id.
 * @return int
 */
function sitepack_child_count($post_id) {
    static $cache = [];
    if (!isset($cache[$post_id])) {
        $cache[$post_id] = count(sitepack_child_ids($post_id));
    }
    return $cache[$post_id];
}

/**
 * Find a post on THIS site by the uid a package refers to it by.
 *
 * Mirrors the first step of sitepack_find_target(), which cannot be reused here because that
 * function needs a whole packaged item and all that is known about a parent is its uid.
 *
 * @param string $uid Packaged uid.
 * @return int Post id, or 0.
 */
function sitepack_find_by_uid($uid) {
    global $wpdb;

    if ('' === (string) $uid) { return 0; }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- meta_value lookup, no core API for it.
    $id = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sitepack_uid' AND meta_value = %s LIMIT 1",
        $uid
    ));
    // phpcs:enable

    return ($id && get_post($id)) ? $id : 0;
}

/**
 * Order packaged items so a parent is always applied before its children.
 *
 * A package normally arrives in that order already, because that is how it was built. It does
 * not have to: the files are read with glob(), packages can be hand edited, and an add-on can
 * add items. Sorting here means the apply cannot depend on the order files happen to come back
 * in. Anything whose parent is not in the package sorts with the parents, since nothing in the
 * package is waiting on it.
 *
 * @param array[] $items Packaged items.
 * @return array[]
 */
function sitepack_order_items(array $items) {
    $uids = [];
    foreach ($items as $it) {
        if (isset($it['uid'])) { $uids[$it['uid']] = true; }
    }

    $parents = [];
    $kids    = [];
    foreach ($items as $it) {
        $puid = isset($it['parent_uid']) ? (string) $it['parent_uid'] : '';
        if ('' !== $puid && isset($uids[$puid])) { $kids[] = $it; } else { $parents[] = $it; }
    }

    return array_merge($parents, $kids);
}
