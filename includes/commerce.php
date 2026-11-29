<?php
/**
 * Shops: WooCommerce and Easy Digital Downloads.
 *
 * Everything here is feature detected and the plugin is complete without any of it. A product
 * is still just a post, so most of a shop travels through the ordinary packaging path. This
 * file is the short list of places where that is not enough.
 *
 * WooCommerce, where the gap was real:
 *
 *   - A variable product is a `product` row plus a hidden `product_variation` row per
 *     variation. `product_variation` is registered `public => false` with no `show_ui`, so it
 *     is invisible to `get_post_types(['show_ui' => true])` and was never packaged. A variable
 *     product arrived with no variations, which is a product nobody can buy, and it looked
 *     fine on the screen. Registering it as a child type fixes that.
 *   - A variation records its chosen value as meta `attribute_pa_<name>` holding a TERM SLUG.
 *     The slug travels fine, but it is meaningless unless the `pa_<name>` attribute exists on
 *     the receiving site, and global attributes are rows in a WooCommerce table rather than
 *     ordinary taxonomies. So the definitions travel with the item and are recreated first.
 *
 * Easy Digital Downloads needed much less. `download` is a normal, visible post type and EDD
 * keeps variable prices in ordinary post meta (`edd_variable_prices`), not in child posts, so
 * variable pricing already travelled correctly as a live PHP value. The one real gap is that
 * a download's FILES can be media library items referenced by an id nested inside an array,
 * where neither the media scan nor the id remap could see them.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/* ------------------------------------------------------------------ what is installed */

/**
 * @return bool
 */
function sitepack_has_woocommerce() {
    return post_type_exists('product_variation') || class_exists('WooCommerce');
}

/**
 * @return bool
 */
function sitepack_has_edd() {
    return post_type_exists('download') && (function_exists('EDD') || class_exists('Easy_Digital_Downloads'));
}

/* ------------------------------------------------------------------ children */

/**
 * WooCommerce variations travel with their product, never on their own.
 *
 * @param array<string,string[]> $map Parent type => child types.
 * @return array<string,string[]>
 */
function sitepack_commerce_child_types($map) {
    if (sitepack_has_woocommerce()) {
        $map['product'] = array_merge(
            isset($map['product']) ? (array) $map['product'] : [],
            ['product_variation']
        );
    }
    return $map;
}
add_filter('sitepack_child_types', 'sitepack_commerce_child_types');

/* ------------------------------------------------------------------ what must not travel */

/**
 * Custom fields that point at OTHER products by id.
 *
 * Upsells, cross-sells, grouped children and EDD bundles are all lists of post ids. A post id
 * means nothing on the other site, so copied verbatim they point at whatever unrelated content
 * holds those ids there: a shop would show a customer the wrong products, priced wrongly.
 *
 * Dropping them is the honest default. The relationship is not lost, it simply has to be set
 * once on the receiving site, and a site that packages its whole catalogue at once can opt
 * back in through `sitepack_meta_denylist` knowing what it is asking for.
 *
 * @param string[] $keys Meta keys.
 * @return string[]
 */
function sitepack_commerce_denylist($keys) {
    return array_merge($keys, [
        // WooCommerce: lists of product ids.
        '_upsell_ids', '_crosssell_ids', '_children',

        // WooCommerce: derived, rebuilt from the variations themselves on arrival.
        '_price',

        // Easy Digital Downloads: a bundle is a list of download ids.
        '_edd_bundled_products', '_edd_bundled_products_conditions',
    ]);
}
add_filter('sitepack_meta_denylist', 'sitepack_commerce_denylist');

/* ------------------------------------------------------------------ media hidden in arrays */

/**
 * Meta keys holding a LIST of rows where one column is an attachment id.
 *
 * `sitepack_id_meta_keys()` covers a field whose whole value is an id. This covers the other
 * shape: an array of rows, one key of which is an id. EDD's download files are the case that
 * matters, because a download's files are frequently media library items and without this they
 * are neither packaged nor renumbered.
 *
 * @return array<string,string> Meta key => the key inside each row that holds the id.
 */
function sitepack_nested_id_meta() {
    $map = [];
    if (sitepack_has_edd()) {
        $map['edd_download_files'] = 'attachment_id';
    }

    /**
     * Filter meta keys whose value is a list of rows carrying an attachment id.
     *
     * @param array<string,string> $map Meta key => id key within each row.
     */
    return (array) apply_filters('sitepack_nested_id_meta', $map);
}

/**
 * Add attachments that are only referenced from inside an array to a post's media list.
 *
 * @param int[] $ids     Attachment ids already found.
 * @param int   $post_id Post id.
 * @return int[]
 */
function sitepack_commerce_media_ids($ids, $post_id) {
    foreach (sitepack_nested_id_meta() as $key => $idkey) {
        $rows = get_post_meta($post_id, $key, true);
        if (!is_array($rows)) { continue; }
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row[$idkey])) { continue; }
            $att = (int) $row[$idkey];
            if ($att > 0 && 'attachment' === get_post_type($att)) { $ids[] = $att; }
        }
    }
    sort($ids);
    return array_values(array_unique($ids));
}
add_filter('sitepack_media_ids', 'sitepack_commerce_media_ids', 10, 2);

/**
 * Renumber those same nested ids on arrival.
 *
 * The generic remap deliberately refuses to rewrite every number it finds, because a blanket
 * rule also hits page builder element ids. It does remap a bare integer, but these are stored
 * as strings, so they need naming explicitly.
 *
 * @param mixed          $value Decoded, rewritten meta value.
 * @param string         $key   Meta key.
 * @param array<int,int> $map   Old attachment id => new attachment id.
 * @return mixed
 */
function sitepack_commerce_import_meta($value, $key, $map) {
    $nested = sitepack_nested_id_meta();
    if (!$map || !isset($nested[$key]) || !is_array($value)) { return $value; }

    $idkey = $nested[$key];
    foreach ($value as $i => $row) {
        if (!is_array($row) || !isset($row[$idkey])) { continue; }
        $old = (int) $row[$idkey];
        if ($old > 0 && isset($map[$old])) {
            // Keep the original string-or-int shape the shop wrote.
            $value[$i][$idkey] = is_string($row[$idkey]) ? (string) $map[$old] : $map[$old];
        }
    }
    return $value;
}
add_filter('sitepack_import_meta_value', 'sitepack_commerce_import_meta', 10, 3);

/* ------------------------------------------------------------------ woo global attributes */

/**
 * The global attribute definitions a product's taxonomies depend on.
 *
 * A `pa_size` taxonomy is not registered by anything on a site that has never defined a Size
 * attribute, so its terms would be skipped on arrival and every variation using it would be
 * orphaned. The definition is small, so it travels with the item that needs it.
 *
 * @param string[] $taxonomies Taxonomy names used by the item.
 * @return array[] Attribute definitions.
 */
function sitepack_woo_attribute_defs($taxonomies) {
    if (!sitepack_has_woocommerce() || !function_exists('wc_get_attribute_taxonomies')) {
        return [];
    }

    $defs = [];
    foreach ((array) wc_get_attribute_taxonomies() as $att) {
        $name = 'pa_' . $att->attribute_name;
        if (!in_array($name, (array) $taxonomies, true)) { continue; }
        $defs[] = [
            'name'    => (string) $att->attribute_name,
            'label'   => (string) $att->attribute_label,
            'type'    => (string) $att->attribute_type,
            'orderby' => (string) $att->attribute_orderby,
            'public'  => (int) $att->attribute_public,
        ];
    }
    return $defs;
}

/**
 * Attach the attribute definitions to any item whose terms need them.
 *
 * @param array   $item The packaged item.
 * @param WP_Post $p    The post it came from.
 * @return array
 */
function sitepack_commerce_pack_item($item, $p) {
    $taxes = isset($item['terms']) ? array_keys((array) $item['terms']) : [];

    // A variation names its attribute in meta rather than in terms.
    foreach (array_keys((array) (isset($item['meta']) ? $item['meta'] : [])) as $k) {
        if (0 === strpos($k, 'attribute_pa_')) { $taxes[] = substr($k, strlen('attribute_')); }
    }

    $defs = sitepack_woo_attribute_defs(array_unique($taxes));
    if ($defs) { $item['wc_attributes'] = $defs; }

    return $item;
}
add_filter('sitepack_pack_item', 'sitepack_commerce_pack_item', 10, 2);

/**
 * Recreate any missing global attribute before the item's terms are written.
 *
 * Two steps, and the second is easy to miss: wc_create_attribute() writes the row, but
 * WooCommerce registers its `pa_*` taxonomies on `init`, which is long past by the time an
 * import runs. Without registering it here as well, `taxonomy_exists()` stays false for the
 * rest of the request and the terms are skipped anyway. WooCommerce registers it properly on
 * the next request.
 *
 * @param array $item Packaged item.
 */
function sitepack_commerce_before_terms($item) {
    if (empty($item['wc_attributes']) || !function_exists('wc_create_attribute')) { return; }

    foreach ((array) $item['wc_attributes'] as $def) {
        if (empty($def['name'])) { continue; }
        $taxonomy = 'pa_' . $def['name'];

        if (!taxonomy_exists($taxonomy) && !sitepack_woo_attribute_exists($def['name'])) {
            $made = wc_create_attribute([
                'name'         => isset($def['label']) ? $def['label'] : $def['name'],
                'slug'         => $def['name'],
                'type'         => isset($def['type']) ? $def['type'] : 'select',
                'order_by'     => isset($def['orderby']) ? $def['orderby'] : 'menu_order',
                'has_archives' => !empty($def['public']),
            ]);
            if (is_wp_error($made)) { continue; }
        }

        if (!taxonomy_exists($taxonomy)) {
            register_taxonomy($taxonomy, ['product', 'product_variation'], [
                'hierarchical' => false,
                'show_ui'      => false,
                'query_var'    => true,
                'rewrite'      => false,
                'public'       => false,
            ]);
        }
    }
}
add_action('sitepack_before_item_terms', 'sitepack_commerce_before_terms');

/**
 * Whether a global attribute with this slug is already defined.
 *
 * @param string $slug Attribute slug, without the pa_ prefix.
 * @return bool
 */
function sitepack_woo_attribute_exists($slug) {
    if (!function_exists('wc_get_attribute_taxonomies')) { return false; }
    foreach ((array) wc_get_attribute_taxonomies() as $att) {
        if ((string) $att->attribute_name === (string) $slug) { return true; }
    }
    return false;
}

/* ------------------------------------------------------------------ after an import */

/**
 * Let the shop rebuild what it derives from the rows we just wrote.
 *
 * WooCommerce keeps a lookup table and a pile of transients for prices, stock and visibility.
 * Writing postmeta directly, which is the only way to copy content faithfully, leaves those
 * stale: a variable product would show the price range it had before the push until something
 * invalidated it.
 *
 * @param array $manifest Package manifest.
 * @param int[] $touched  Post ids created or updated.
 */
function sitepack_commerce_applied($manifest, $touched) {
    if (!sitepack_has_woocommerce()) { return; }

    $products = [];
    foreach ((array) $touched as $id) {
        $type = get_post_type($id);
        if ('product' === $type) {
            $products[] = (int) $id;
        } elseif ('product_variation' === $type) {
            $parent = (int) wp_get_post_parent_id($id);
            if ($parent) { $products[] = $parent; }
        }
    }
    foreach (array_unique($products) as $pid) {
        if (function_exists('wc_delete_product_transients')) { wc_delete_product_transients($pid); }
        if (function_exists('wc_deferred_product_sync')) { wc_deferred_product_sync($pid); }
    }
}
add_action('sitepack_applied', 'sitepack_commerce_applied', 10, 2);
