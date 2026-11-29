<?php
/**
 * Working out which images a piece of content actually uses.
 *
 * There is no single place to look, because content references media in at least three
 * different ways depending on how it was built:
 *
 *   - Page builder layouts and hand written HTML carry an absolute URL and no id at all.
 *   - The block editor adds a `wp-image-<id>` class alongside the URL.
 *   - Featured and social images are a bare id sitting in a custom field.
 *
 * Missing any one of them means a page arrives with holes in it, so all three are searched.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Everything a post's content and custom fields say, flattened into one searchable string.
 *
 * @param int $post_id Post id.
 * @return string
 */
function sitepack_blob($post_id) {
    $p = get_post($post_id);
    if (!$p) { return ''; }

    $parts = [(string) $p->post_content, (string) $p->post_excerpt];
    foreach (get_post_meta($post_id) as $k => $vals) {
        if (!sitepack_meta_allowed($k)) { continue; }
        foreach ((array) $vals as $v) {
            $parts[] = is_scalar($v) ? (string) $v : maybe_serialize($v);
        }
    }

    // Unescape the JSON slashes so one pattern matches both spellings of a URL.
    return str_replace('\\/', '/', implode(' ', $parts));
}

/**
 * Resolve a media URL to its attachment, including resized variants.
 *
 * A post usually references `photo-800x600.jpg`, which is a generated size and not an
 * attachment in its own right, so the dimensions are stripped before the second attempt.
 *
 * @param string $url Media URL.
 * @return int Attachment id, or 0.
 */
function sitepack_url_to_id($url) {
    $id = attachment_url_to_postid($url);
    if ($id) { return (int) $id; }

    $full = preg_replace('/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $url);
    return $full === $url ? 0 : (int) attachment_url_to_postid($full);
}

/**
 * Every attachment a post depends on.
 *
 * @param int $post_id Post id.
 * @return int[] Sorted attachment ids.
 */
function sitepack_media_ids($post_id) {
    $blob = sitepack_blob($post_id);
    $ids  = [];

    // 1. Block editor image classes.
    if (preg_match_all('/wp-image-(\d+)/', $blob, $m)) {
        $ids = array_merge($ids, $m[1]);
    }

    // 2. Custom fields that hold an id, including comma separated galleries.
    foreach (sitepack_id_meta_keys() as $k) {
        $v = get_post_meta($post_id, $k, true);
        if (!$v) { continue; }
        foreach (preg_split('/[^0-9]+/', (string) $v) as $piece) {
            if ('' !== $piece) { $ids[] = $piece; }
        }
    }

    // 3. Absolute URLs pointing into this site's uploads folder.
    $baseurl = untrailingslashit(wp_get_upload_dir()['baseurl']);
    $host    = preg_replace('#^https?://#', '', $baseurl);
    $pattern = '#(?:https?:)?//' . preg_quote($host, '#')
             . '/[^"\'\s<>)\\\\]+?\.(?:jpe?g|png|gif|webp|avif|svg|mp4|webm|m4a|mp3|pdf)#i';
    if (preg_match_all($pattern, $blob, $m)) {
        foreach (array_unique($m[0]) as $url) {
            $id = sitepack_url_to_id($url);
            if ($id) { $ids[] = $id; }
        }
    }

    $out = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        if ($id > 0 && 'attachment' === get_post_type($id)) { $out[] = $id; }
    }
    sort($out);

    /**
     * Filter the attachments that travel with a post.
     *
     * @param int[] $out     Attachment ids.
     * @param int   $post_id Post id.
     */
    return (array) apply_filters('sitepack_media_ids', $out, $post_id);
}

/**
 * Image count for one row of the export list. Cached per request; the listing asks repeatedly.
 *
 * @param int $post_id Post id.
 * @return int
 */
function sitepack_media_count($post_id) {
    static $cache = [];
    if (!isset($cache[$post_id])) {
        $cache[$post_id] = count(sitepack_media_ids($post_id));
    }
    return $cache[$post_id];
}

/**
 * Every file on disk belonging to one attachment.
 *
 * The original, each generated size, and the pre-scaling original WordPress keeps for large
 * uploads. Shipping the generated sizes rather than rebuilding them on arrival means a post
 * that references `photo-621x1024.png` finds that exact file waiting for it, and it also means
 * the destination does not need an image library installed.
 *
 * @param int $att_id Attachment id.
 * @return string[] Paths relative to the uploads folder.
 */
function sitepack_attachment_files($att_id) {
    $file = get_post_meta($att_id, '_wp_attached_file', true);
    if (!$file) { return []; }

    $dir   = dirname($file);
    $dir   = ('.' === $dir || '' === $dir) ? '' : $dir . '/';
    $files = [$file];
    $meta  = wp_get_attachment_metadata($att_id);

    if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
        foreach ($meta['sizes'] as $s) {
            if (!empty($s['file'])) { $files[] = $dir . $s['file']; }
        }
    }
    if (!empty($meta['original_image'])) {
        $files[] = $dir . $meta['original_image'];
    }

    return array_values(array_unique($files));
}
