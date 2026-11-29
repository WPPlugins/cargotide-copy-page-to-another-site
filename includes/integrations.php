<?php
/**
 * Optional integrations. Every one is feature detected, and the plugin works fully without any.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/* ------------------------------------------------------------------ media folders */

/**
 * The media folder path an attachment sits in, outermost folder first.
 *
 * FileBird keeps its folders in its own tables rather than a taxonomy, so there is no generic
 * way to read them. Sites using a different folder plugin can supply their own reader through
 * the filter and the rest of the plugin does not care which one answered.
 *
 * @param int $att_id Attachment id.
 * @return string[]|null
 */
function sitepack_media_folder($att_id) {
    global $wpdb;

    $path = null;
    /* esc_sql() rather than a plain concatenation: a table name cannot be a prepare()
       placeholder until WP 6.2's %i, and this plugin runs from 5.6. The names are built from
       $wpdb->prefix, which is configuration, but saying so in a comment convinces nobody and
       nothing. The VALUES below still go through prepare(). */
    $t    = esc_sql($wpdb->prefix . 'fbv');
    $r    = esc_sql($wpdb->prefix . 'fbv_attachment_folder');

    /* A table name cannot be a prepare() placeholder, and both of these are built from
       $wpdb->prefix, which is configuration rather than input. The values still go through
       prepare(). */
    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
        $fid   = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT folder_id FROM {$r} WHERE attachment_id = %d LIMIT 1", $att_id));
        $steps = [];
        $guard = 0;
        while ($fid && $guard++ < 12) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT name, parent FROM {$t} WHERE id = %d", $fid));
            if (!$row) { break; }
            array_unshift($steps, $row->name);
            $fid = (int) $row->parent;
        }
        $path = $steps ? $steps : null;
    }
    // phpcs:enable

    /**
     * Filter the media folder path read for an attachment.
     *
     * @param string[]|null $path   Folder names, outermost first, or null.
     * @param int           $att_id Attachment id.
     */
    return apply_filters('sitepack_media_folder', $path, $att_id);
}

/**
 * Put an attachment back into the same media folder on the destination, creating it if needed.
 *
 * @param int      $att_id Attachment id.
 * @param string[] $path   Folder names, outermost first.
 * @return bool
 */
function sitepack_media_folder_set($att_id, $path) {
    if (!$path) { return false; }

    /**
     * Short-circuit folder assignment with a different media folder plugin.
     *
     * @param bool|null $handled Return true or false to take over, null to continue.
     * @param int       $att_id  Attachment id.
     * @param string[]  $path    Folder names, outermost first.
     */
    $handled = apply_filters('sitepack_pre_media_folder_set', null, $att_id, $path);
    if (null !== $handled) { return (bool) $handled; }

    if (!class_exists('\FileBird\Model\Folder')) { return false; }

    $parent = 0;
    foreach ($path as $name) {
        $r = \FileBird\Model\Folder::newOrGet($name, $parent);
        if (empty($r['id'])) { return false; }
        $parent = (int) $r['id'];
    }
    \FileBird\Model\Folder::setFoldersForPosts([$att_id], [$parent]);
    return true;
}

/* ------------------------------------------------------------------ page builders */

/**
 * Throw away a page builder's compiled CSS for a post and rebuild it.
 *
 * Elementor compiles each page's CSS to a file keyed by post id and will happily serve the old
 * one, so an imported page can arrive with the previous page's styling until something clears
 * it. Nothing happens on sites that do not use it.
 *
 * @param int $post_id Post id.
 * @return bool Whether a builder cache was cleared.
 */
function sitepack_clear_builder_cache($post_id) {
    $done = false;

    if (class_exists('\Elementor\Plugin')) {
        delete_post_meta($post_id, '_elementor_css');
        delete_post_meta($post_id, '_elementor_element_cache');
        if (class_exists('\Elementor\Core\Files\CSS\Post')) {
            \Elementor\Core\Files\CSS\Post::create($post_id)->update();
        }
        $done = true;
    }

    /**
     * Fires after an imported post's page builder cache has been cleared.
     *
     * @param int $post_id Post id.
     */
    do_action('sitepack_clear_builder_cache', $post_id);

    return $done;
}

/** Flush any builder-wide file cache once, after a whole package has been applied. */
function sitepack_flush_builder_cache() {
    if (class_exists('\Elementor\Plugin')
        && isset(\Elementor\Plugin::$instance->files_manager)) {
        \Elementor\Plugin::$instance->files_manager->clear_cache();
    }
    wp_cache_flush();
}
