<?php
/**
 * "Our plugins" tab: a passive showcase of the rest of the ShoreZella family.
 *
 * The free plugins are read live from the WordPress.org Plugin API by author, so a newly
 * released plugin shows up here without this plugin being updated. The paid add-ons are read
 * live from a public, read-only endpoint on the ShoreZella store, with a tiny bundled list as
 * an offline fallback. Both are cached for 12 hours, and a failure is short-cached so a site
 * that cannot reach either one does not retry on every page load.
 *
 * EXTERNAL SERVICES. Two read-only requests, made only when an administrator opens this tab:
 * api.wordpress.org through core's own plugins_api() (the same call the plugin browser makes),
 * and the ShoreZella store's public plugin list. Neither sends anything about this site. Both
 * are declared in readme.txt under External services.
 *
 * The tab is passive by design: a nav tab someone chooses to open, never an admin notice.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * The store the add-on catalog is read from. A code constant, editable for a staging store,
 * never an admin field: it is product identity, not site configuration.
 */
if (!defined('SITEPACK_STORE_URL')) {
    define('SITEPACK_STORE_URL', 'https://shorezella.com');
}

/** The wordpress.org author whose plugins fill the free list. */
function sitepack_plugins_author() {
    return (string) apply_filters('sitepack_plugins_author', 'shorezella');
}

/** The store base address, without a trailing slash. */
function sitepack_store_url() {
    return untrailingslashit((string) apply_filters('sitepack_store_url', SITEPACK_STORE_URL));
}

/**
 * This plugin's own wordpress.org slug, so it is never advertised to the person already
 * running it. Derived from the folder name rather than hardcoded.
 *
 * @return string
 */
function sitepack_own_slug() {
    return dirname(SITEPACK_BASENAME);
}

/**
 * The paid add-ons, from the store endpoint. Cached 12 hours, failures cached 1 hour.
 *
 * @return array<int,array<string,string>>
 */
function sitepack_fetch_store_addons() {
    $key    = 'sitepack_store_addons';
    $cached = get_transient($key);
    if (is_array($cached)) { return $cached; }

    $res = wp_remote_get(sitepack_store_url() . '/wp-json/shorezella/v1/plugins', ['timeout' => 12]);
    if (is_wp_error($res) || 200 !== (int) wp_remote_retrieve_response_code($res)) {
        set_transient($key, [], HOUR_IN_SECONDS);
        return [];
    }

    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($data)) {
        set_transient($key, [], HOUR_IN_SECONDS);
        return [];
    }

    $items = [];
    foreach ($data as $row) {
        if (!is_array($row) || empty($row['name'])) { continue; }
        $items[] = [
            'name'  => wp_strip_all_tags((string) $row['name']),
            'desc'  => isset($row['desc']) ? wp_strip_all_tags((string) $row['desc']) : '',
            'url'   => isset($row['url']) ? esc_url_raw((string) $row['url']) : '',
            'icon'  => isset($row['icon']) ? esc_url_raw((string) $row['icon']) : '',
            'price' => isset($row['price']) ? sanitize_text_field((string) $row['price']) : '',
        ];
    }

    set_transient($key, $items, 12 * HOUR_IN_SECONDS);
    return $items;
}

/**
 * Used only when the store cannot be reached, so the section is never empty.
 *
 * @return array<int,array<string,string>>
 */
function sitepack_bundled_products() {
    return (array) apply_filters('sitepack_bundled_products', [
        [
            'name'  => __('CargoTide Pro', 'cargotide-copy-page-to-another-site'),
            'desc'  => __('Pull as well as push, conflict detection, push history with one-click undo, automatic sync, saved push profiles and WP-CLI.', 'cargotide-copy-page-to-another-site'),
            'url'   => SITEPACK_PRO_URL,
            'icon'  => 'dashicons-upload',
            'price' => '',
        ],
    ]);
}

/**
 * This author's wordpress.org plugins, normalised. Cached 12 hours, failures 1 hour.
 *
 * @return array<int,array<string,mixed>>
 */
function sitepack_fetch_wporg_plugins() {
    $key    = 'sitepack_our_plugins';
    $cached = get_transient($key);
    if (is_array($cached)) { return $cached; }

    if (!function_exists('plugins_api')) {
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    }

    $res = plugins_api('query_plugins', [
        'author'   => sitepack_plugins_author(),
        'per_page' => 24,
        'fields'   => [
            'icons'             => true,
            'short_description' => true,
            'rating'            => true,
            'num_ratings'       => true,
            'slug'              => true,
            'active_installs'   => true,
        ],
    ]);

    if (is_wp_error($res) || empty($res->plugins)) {
        set_transient($key, [], HOUR_IN_SECONDS);
        return [];
    }

    $self  = sitepack_own_slug();
    $items = [];
    foreach ($res->plugins as $plugin) {
        $plugin = (array) $plugin;
        $slug   = isset($plugin['slug']) ? (string) $plugin['slug'] : '';
        if ('' === $slug || $self === $slug) { continue; }

        $icons = isset($plugin['icons']) ? (array) $plugin['icons'] : [];
        $icon  = '';
        foreach (['svg', '2x', '1x', 'default'] as $size) {
            if (!empty($icons[$size])) { $icon = (string) $icons[$size]; break; }
        }

        $items[] = [
            'name'     => isset($plugin['name']) ? wp_strip_all_tags((string) $plugin['name']) : $slug,
            'slug'     => $slug,
            'desc'     => isset($plugin['short_description']) ? wp_strip_all_tags((string) $plugin['short_description']) : '',
            'icon'     => $icon,
            'rating'   => isset($plugin['rating']) ? (float) $plugin['rating'] : 0,
            'ratings'  => isset($plugin['num_ratings']) ? (int) $plugin['num_ratings'] : 0,
            'installs' => isset($plugin['active_installs']) ? (int) $plugin['active_installs'] : 0,
            'url'      => 'https://wordpress.org/plugins/' . $slug . '/',
        ];
    }

    set_transient($key, $items, 12 * HOUR_IN_SECONDS);
    return $items;
}

/**
 * One card. Shared by the free and the paid lists so they cannot look like two designs.
 *
 * @param array $item   Normalised plugin data.
 * @param bool  $is_pro Whether this is a paid add-on.
 */
function sitepack_render_plugin_card($item, $is_pro = false) {
    $name = isset($item['name']) ? (string) $item['name'] : '';
    $desc = isset($item['desc']) ? (string) $item['desc'] : '';
    $url  = isset($item['url']) ? (string) $item['url'] : '';
    $icon = isset($item['icon']) ? (string) $item['icon'] : '';

    /* A dashicon slug for the bundled fallback, an image address for everything live. */
    $is_dashicon = (0 === strpos($icon, 'dashicons-'));

    echo '<div class="cargotide-plugincard"><div class="cargotide-plugincard-icon">';
    if ('' === $icon) {
        echo '<span class="dashicons dashicons-admin-plugins"></span>';
    } elseif ($is_dashicon) {
        printf('<span class="dashicons %s"></span>', esc_attr($icon));
    } else {
        printf('<img src="%s" alt="" loading="lazy" width="48" height="48">', esc_url($icon));
    }
    echo '</div><div class="cargotide-plugincard-body"><strong>' . esc_html($name);
    if ($is_pro) {
        echo ' <span class="cargotide-pro-pill">PRO</span>';
    }
    echo '</strong>';
    printf('<p class="description">%s</p>', esc_html($desc));

    if ($is_pro && !empty($item['price'])) {
        printf('<p class="cargotide-plugincard-price">%s</p>', esc_html($item['price']));
    }

    if (!$is_pro && !empty($item['ratings']) && function_exists('wp_star_rating')) {
        echo '<div class="cargotide-plugincard-meta">';
        wp_star_rating([
            'rating' => (float) $item['rating'],
            'type'   => 'percent',
            'number' => (int) $item['ratings'],
        ]);
        if (!empty($item['installs'])) {
            printf(
                '<span class="cargotide-plugincard-installs">%s</span>',
                esc_html(sprintf(
                    /* translators: %s: formatted active install count, for example "1,000". */
                    __('%s+ active installs', 'cargotide-copy-page-to-another-site'),
                    number_format_i18n((int) $item['installs'])
                ))
            );
        }
        echo '</div>';
    }

    if ('' !== $url) {
        printf(
            '<a class="button%s" href="%s" target="_blank" rel="noopener">%s</a>',
            $is_pro ? ' button-primary' : '',
            esc_url($url),
            esc_html($is_pro ? __('Upgrade to Pro', 'cargotide-copy-page-to-another-site') : __('View plugin', 'cargotide-copy-page-to-another-site'))
        );
    }
    echo '</div></div>';
}

/** The tab body. */
function sitepack_tab_plugins() {
    $free = sitepack_fetch_wporg_plugins();
    $pro  = sitepack_fetch_store_addons();
    if (!$pro) { $pro = sitepack_bundled_products(); }

    echo '<div class="shorezella-card">';
    echo '<h2>' . esc_html__('More plugins from ShoreZella', 'cargotide-copy-page-to-another-site') . '</h2>';
    echo '<p class="cargotide-intro">'
       . esc_html__('The other tools we make. This list updates itself as we release new ones.', 'cargotide-copy-page-to-another-site')
       . '</p>';

    if ($free) {
        echo '<div class="cargotide-plugingrid">';
        foreach ($free as $item) { sitepack_render_plugin_card($item, false); }
        echo '</div>';
    }

    if ($pro) {
        echo '<h2 class="cargotide-plugins-subhead">' . esc_html__('Premium add-ons', 'cargotide-copy-page-to-another-site') . '</h2>';
        echo '<div class="cargotide-plugingrid">';
        foreach ($pro as $item) { sitepack_render_plugin_card($item, true); }
        echo '</div>';
    }

    if (!$free) {
        sitepack_empty_state(__('The plugin list could not be loaded just now. Zella will try again shortly, or open shorezella.com to see everything.', 'cargotide-copy-page-to-another-site'));
    }

    echo '</div>';
}
