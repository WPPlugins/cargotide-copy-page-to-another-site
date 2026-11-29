<?php
/**
 * Building a package: the content, its custom fields, its terms, and every file it uses.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * A stable identity for a piece of content, so pushing it twice updates rather than duplicates.
 *
 * The post id is not that identity: two sites number their content independently, and a slug
 * can be edited later. Once a post has been packaged its uid is written down and reused.
 *
 * @param WP_Post $post Post.
 * @return string
 */
function sitepack_uid($post) {
    $existing = get_post_meta($post->ID, '_sitepack_uid', true);
    if ($existing) { return $existing; }

    /* A draft has no slug, so every slug-less post of one type would share the uid
       "sitepack:page:". The first to arrive stores it, and the NEXT draft sent matches that
       uid and overwrites the first. The sending site's id means nothing on the other side,
       but a uid does not have to mean anything: it has to be stable here and unique here,
       and it is both. */
    if ('' === (string) $post->post_name) {
        return 'sitepack:' . $post->post_type . ':#' . (int) $post->ID;
    }

    return 'sitepack:' . $post->post_type . ':' . $post->post_name;
}

/**
 * @param int $post_id Post id.
 * @return array|null
 */
function sitepack_pack_post($post_id) {
    $p = get_post($post_id);
    if (!$p) { return null; }

    $fields = [];
    foreach ([
        'post_title', 'post_name', 'post_content', 'post_excerpt', 'post_status', 'post_type',
        'post_parent', 'menu_order', 'post_date', 'post_date_gmt', 'post_password',
        'comment_status', 'ping_status', 'post_mime_type',
    ] as $f) {
        $fields[$f] = $p->$f;
    }

    $meta = [];
    foreach (get_post_meta($post_id) as $k => $vals) {
        if (!sitepack_meta_allowed($k)) { continue; }
        $meta[$k] = array_map(static function ($v) {
            return sitepack_encode(maybe_unserialize($v));
        }, (array) $vals);
    }

    /* Terms carry their name and their parent's slug so the destination can build a missing
       branch of a hierarchy in the right shape rather than flattening it. */
    $terms = [];
    foreach (get_object_taxonomies($p->post_type) as $tax) {
        $tt = wp_get_object_terms($post_id, $tax);
        if (is_wp_error($tt) || !$tt) { continue; }
        foreach ($tt as $t) {
            $parent = $t->parent ? get_term($t->parent, $tax) : null;
            $terms[$tax][] = [
                'slug'   => $t->slug,
                'name'   => $t->name,
                'parent' => ($parent && !is_wp_error($parent)) ? $parent->slug : '',
            ];
        }
    }

    $item = [
        'id'    => (int) $post_id,
        'uid'   => sitepack_uid($p),
        'post'  => $fields,
        'meta'  => $meta,
        'terms' => $terms,
    ];

    /* A child carries its parent's UID as well as the raw post_parent, because a post id means
       nothing on the other site. The raw value stays in the package so a hand inspection still
       shows what it was here, but the importer resolves the uid and ignores it. */
    if ($p->post_parent) {
        $parent = get_post($p->post_parent);
        if ($parent) { $item['parent_uid'] = sitepack_uid($parent); }
    }

    /**
     * Filter one item as it is packaged.
     *
     * The single point where a packaged item exists in full, so it is the one place an add-on
     * can apply a saved rule to it: force a status, rewrite a URL in the content, remap a term.
     * Passthrough in the free plugin.
     *
     * Anything returned is written to the package as-is, so a filter must keep the shape
     * (id, uid, post, meta, terms) and must not introduce a post type the receiving site will
     * refuse. Rules that change what content SAYS belong here rather than on the receiving
     * side, because the receiver may not be running the add-on at all.
     *
     * @param array   $item The packaged item.
     * @param WP_Post $p    The post it was built from.
     */
    return (array) apply_filters('sitepack_pack_item', $item, $p);
}

/**
 * @param int $att_id Attachment id.
 * @return array|null
 */
function sitepack_pack_attachment($att_id) {
    $a = get_post($att_id);
    if (!$a) { return null; }

    $meta = [];
    foreach (get_post_meta($att_id) as $k => $vals) {
        if (in_array($k, ['_edit_lock', '_edit_last'], true)) { continue; }
        $meta[$k] = array_map(static function ($v) {
            return sitepack_encode(maybe_unserialize($v));
        }, (array) $vals);
    }

    return [
        'id'      => (int) $att_id,
        'title'   => $a->post_title,
        'name'    => $a->post_name,
        'excerpt' => $a->post_excerpt,   // caption
        'content' => $a->post_content,   // description
        'mime'    => $a->post_mime_type,
        'date'    => $a->post_date,
        'alt'     => get_post_meta($att_id, '_wp_attachment_image_alt', true),
        'file'    => get_post_meta($att_id, '_wp_attached_file', true),
        'files'   => sitepack_attachment_files($att_id),
        'meta'    => $meta,
        'folder'  => sitepack_media_folder($att_id),
    ];
}

/**
 * Write a zip, preferring the zip extension and falling back to the copy bundled with WordPress.
 *
 * @param string $dir     Folder to compress.
 * @param string $zipfile Destination file.
 * @return true|WP_Error
 */
function sitepack_zip_folder($dir, $zipfile) {
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if (true !== $zip->open($zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            return new WP_Error('sitepack_zip', __('Could not create the zip file.', 'cargotide-copy-page-to-another-site'));
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($dir))), '/');
            $file->isDir() ? $zip->addEmptyDir($rel) : $zip->addFile($file->getPathname(), $rel);
        }
        $zip->close();
        return true;
    }

    require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
    $zip = new PclZip($zipfile);
    if (0 === $zip->create($dir, PCLZIP_OPT_REMOVE_PATH, $dir)) {
        /* translators: %s: error message from the zip library. */
        return new WP_Error('sitepack_zip', sprintf(__('Zip failed: %s', 'cargotide-copy-page-to-another-site'), $zip->errorInfo(true)));
    }
    return true;
}

/**
 * Build a package from a set of post ids.
 *
 * The one implementation. The export screen and the WP-CLI style entry point both call this, so
 * they cannot produce different packages.
 *
 * @param int[]       $ids    Post ids.
 * @param string      $name   Optional file name stem.
 * @param string|null $outdir Optional destination folder.
 * @return array|WP_Error
 */
function sitepack_build_package(array $ids, $name = '', $outdir = null) {
    $items     = [];
    $media_ids = [];

    /* Some content cannot travel alone: a WooCommerce variable product is one `product` row
       plus a hidden `product_variation` row per variation. Expanding here rather than at the
       call site means every entry point (the export screen, a push, WP-CLI) gets it. */
    foreach (sitepack_expand_children($ids) as $id) {
        $item = sitepack_pack_post($id);
        if (!$item) { continue; }
        $items[]   = $item;
        $media_ids = array_merge($media_ids, sitepack_media_ids($id));
    }
    if (!$items) {
        return new WP_Error('sitepack_empty', __('Nothing to package.', 'cargotide-copy-page-to-another-site'));
    }
    $media_ids = array_values(array_unique($media_ids));

    $option_names = [];
    foreach ($items as $it) {
        $option_names = array_merge($option_names, sitepack_options_for($it['post']['post_type']));
    }
    $option_names = array_values(array_unique($option_names));

    if (!$name) {
        $obj  = get_post_type_object($items[0]['post']['post_type']);
        $stem = $obj ? sanitize_title($obj->labels->singular_name) : $items[0]['post']['post_type'];
        $name = 1 === count($items)
            ? $stem . '-' . $items[0]['post']['post_name']
            : $stem . '-x' . count($items);
    }
    $name   = sanitize_file_name($name);
    $outdir = $outdir ? $outdir : sitepack_uploads_sub('packages');
    $dir    = $outdir . '/cargotide-' . $name . '-' . gmdate('Ymd-His');

    foreach ([$dir . '/items', $dir . '/media/files'] as $d) { wp_mkdir_p($d); }

    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    foreach ($items as $it) {
        file_put_contents($dir . '/items/' . $it['id'] . '.json', wp_json_encode($it, $flags));
    }

    $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
    $media   = [];
    $bytes   = 0;
    $missing = [];

    foreach ($media_ids as $mid) {
        $m = sitepack_pack_attachment($mid);
        if (!$m) { continue; }
        $kept = [];
        foreach ($m['files'] as $rel) {
            $src = $basedir . $rel;
            if (!is_file($src)) { $missing[] = $rel; continue; }
            $dst = $dir . '/media/files/' . $rel;
            if (!is_dir(dirname($dst))) { wp_mkdir_p(dirname($dst)); }
            copy($src, $dst);
            $bytes += filesize($src);
            $kept[] = $rel;
        }
        $m['files'] = $kept;
        $media[]    = $m;
    }
    file_put_contents($dir . '/media/media.json', wp_json_encode($media, $flags));

    $options = [];
    foreach ($option_names as $o) {
        $v = get_option($o);
        if (false !== $v) { $options[$o] = sitepack_encode($v); }
    }
    file_put_contents($dir . '/options.json', wp_json_encode($options, $flags));

    file_put_contents($dir . '/manifest.json', wp_json_encode([
        'format'    => SITEPACK_FORMAT,
        'generator' => 'CargoTide ' . SITEPACK_VERSION,
        'source'    => home_url(),
        'created'   => gmdate('c'),
        'items'     => array_map(static function ($i) {
            return [
                'id'    => $i['id'],
                'type'  => $i['post']['post_type'],
                'uid'   => $i['uid'],
                'title' => $i['post']['post_title'],
            ];
        }, $items),
        'media'     => count($media),
        'options'   => array_keys($options),
    ], $flags));

    $zipfile = $dir . '.zip';
    $zipped  = sitepack_zip_folder($dir, $zipfile);
    sitepack_rmdir($dir);
    if (is_wp_error($zipped)) { return $zipped; }

    /* A push builds a package too, and records its own entry when it lands, so this one
       says only that a file now exists here. `function_exists` because package.php is loaded
       before activity.php and WP-CLI can call this with neither screen involved. */
    if (function_exists('sitepack_log_event')) {
        sitepack_log_event('export', sprintf(
            /* translators: 1: how many items, 2: how many images. */
            __('Built a package: %1$s, %2$s.', 'cargotide-copy-page-to-another-site'),
            sprintf(
                /* translators: %d: how many content items are in the package. */
                _n('%d item', '%d items', count($items), 'cargotide-copy-page-to-another-site'),
                count($items)
            ),
            sprintf(
                /* translators: %d: how many images are in the package. */
                _n('%d image', '%d images', count($media), 'cargotide-copy-page-to-another-site'),
                count($media)
            )
        ));
    }

    return [
        'zip'     => $zipfile,
        'items'   => count($items),
        'media'   => count($media),
        'bytes'   => $bytes,
        'options' => array_keys($options),
        'missing' => $missing,
    ];
}
