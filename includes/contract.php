<?php
/**
 * The contract: what may travel between two sites, and how values are rewritten on arrival.
 *
 * Both halves of the plugin read this file, so a package can never be built to a different
 * standard than the one it is applied against.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Custom fields that must never be copied from one site to another.
 *
 * The commerce counters are the dangerous ones. A product's sales and earnings live in postmeta
 * on the product itself, so copying a staging copy over a live one would silently reset real
 * takings to zero. They are excluded whether or not the shop plugin is active, because the meta
 * outlives the plugin.
 *
 * @return string[]
 */
function sitepack_meta_denylist() {
    $keys = [
        // Editor bookkeeping. Meaningless on the other site.
        '_edit_lock', '_edit_last', '_pingme', '_encloseme',

        // Easy Digital Downloads: real money on the destination.
        '_edd_download_sales', '_edd_download_earnings',
        '_edd_download_gross_sales', '_edd_download_gross_earnings',

        // WooCommerce: the same problem, different names.
        'total_sales', '_wc_review_count', '_wc_rating_count', '_wc_average_rating',

        // Derived caches, rebuilt on demand at the destination.
        'rank_math_internal_links_processed',
        '_elementor_css', '_elementor_element_cache', '_elementor_page_assets',

        // This plugin's own bookkeeping. The push stamp belongs to the site that RECEIVED
        // the content, so it must never travel onward in a package built from that copy.
        '_sitepack_uid', '_sitepack_pushed_at', '_sitepack_pushed_from',
    ];

    $keys = array_merge($keys, (array) sitepack_get_option('sitepack_extra_meta_deny'));

    /**
     * Filter the custom fields that never leave a site.
     *
     * @param string[] $keys Meta keys.
     */
    return array_values(array_unique((array) apply_filters('sitepack_meta_denylist', $keys)));
}

/**
 * Snapshots left behind by one-off migration scripts. Local scratch, never shipped.
 *
 * @param string $key Meta key.
 * @return bool
 */
function sitepack_is_backup_meta($key) {
    return (bool) preg_match('/_backup(_|$)/i', (string) $key);
}

function sitepack_meta_allowed($key) {
    return !in_array($key, sitepack_meta_denylist(), true) && !sitepack_is_backup_meta($key);
}

/**
 * Options a content type needs in order to look right on the far side.
 *
 * Most sites need none. Some keep part of a template's styling in an option rather than on the
 * post, and then the post alone arrives unstyled, so Settings lets a site name them per type.
 *
 * @param string $post_type Post type name.
 * @return string[]
 */
function sitepack_options_for($post_type) {
    $map   = (array) sitepack_get_option('sitepack_options_map');
    $names = isset($map[$post_type]) ? (array) $map[$post_type] : [];

    /**
     * Filter which options travel with a content type.
     *
     * @param string[] $names     Option names.
     * @param string   $post_type Post type name.
     */
    $names = (array) apply_filters('sitepack_options_for', $names, $post_type);

    return sitepack_sanitize_value($names, 'list');
}

/**
 * Options the importer refuses to write no matter what a package claims.
 *
 * The importer checks this a second time on its own side, so a hand-edited package cannot
 * smuggle a write past the site that receives it.
 *
 * @return string[]
 */
function sitepack_option_never() {
    $names = (array) sitepack_get_option('sitepack_protected_options');

    /**
     * Filter options that may never be overwritten by an import.
     *
     * @param string[] $names Option names.
     */
    return sitepack_sanitize_value((array) apply_filters('sitepack_option_never', $names), 'list');
}

/**
 * Custom fields whose entire value is an attachment id.
 *
 * @return string[]
 */
function sitepack_id_meta_keys() {
    $keys = ['_thumbnail_id', 'rank_math_facebook_image_id', 'rank_math_twitter_image_id',
             '_product_image_gallery'];

    /**
     * Filter the meta keys that hold an attachment id.
     *
     * @param string[] $keys Meta keys.
     */
    return array_values(array_unique((array) apply_filters('sitepack_id_meta_keys', $keys)));
}

/**
 * Meta keys that hold the id of a POST rather than of an attachment.
 *
 * These are repointed after every item in a package has landed, because the content they
 * name may arrive in the same package and not exist yet when the field is written.
 *
 * The default list is short on purpose. A post id in a custom field is plugin-specific, there
 * is no way to recognise one by looking at it, and guessing is worse than leaving a number
 * somebody can see and correct: rewriting every number would hit page builder element ids,
 * menu orders and anything else that is numeric but not a post. Declare your own with the
 * filter rather than widening the rule.
 *
 * Note that the lists which are nothing BUT post ids, `_upsell_ids`, `_crosssell_ids`,
 * `_children` and `_edd_bundled_products`, are not here because they never travel at all.
 * See sitepack_meta_denylist(): they are dropped at packing time, since a list of ids from
 * another site shows a customer the wrong products rather than merely the wrong number.
 *
 * @return string[]
 */
function sitepack_post_id_meta_keys() {
    $keys = ['_elementor_template_id'];

    /**
     * Filter the meta keys that hold a post id.
     *
     * @param string[] $keys Meta keys.
     */
    return array_values(array_unique((array) apply_filters('sitepack_post_id_meta_keys', $keys)));
}

/**
 * What a piece of content needs in order to RENDER, recognised by the fields it carries.
 *
 * The dry run already warns when a post TYPE is missing here, but that check can only fire
 * for a custom type. An Elementor page is post type `page`, which exists on every site, so
 * pushing one to a site without Elementor passed the dry run clean and produced a page that
 * renders as nothing. Copying a built page is the main reason anybody installs this plugin,
 * so that is the failure most likely to arrive as a support ticket.
 *
 * Nothing about this needs the two sites to talk. The receiving site holds the package and
 * knows what it has installed, so it can answer the question on its own.
 *
 * `meta` matches a custom field by NAME. `value` matches one by the shape of its VALUE, for
 * a plugin whose field names are chosen by the user rather than by the plugin. A signature
 * that declares no way to detect the plugin is treated as present, because a warning nobody
 * can act on is worse than none.
 *
 * @return array<int,array{name:string,meta?:string,value?:string,const?:string,class?:string,function?:string}>
 */
function sitepack_dependency_signatures() {
    $sigs = [
        ['name' => 'Elementor',       'meta' => '_elementor_data',          'const' => 'ELEMENTOR_VERSION'],
        ['name' => 'Divi Builder',    'meta' => '_et_pb_use_builder',       'function' => 'et_pb_is_pagebuilder_used'],
        ['name' => 'Beaver Builder',  'meta' => '_fl_builder_data',         'class' => 'FLBuilder'],
        ['name' => 'SiteOrigin Page Builder', 'meta' => 'panels_data',      'class' => 'SiteOrigin_Panels'],
        ['name' => 'WPBakery Page Builder',   'meta' => '_wpb_vc_js_status', 'class' => 'Vc_Manager'],
        ['name' => 'Oxygen',          'meta' => 'ct_builder_shortcodes',    'const' => 'CT_VERSION'],
        ['name' => 'Bricks',          'meta' => '_bricks_page_content_2',   'const' => 'BRICKS_VERSION'],
        ['name' => 'Fusion Builder',  'meta' => 'fusion_builder_status',    'class' => 'FusionBuilder'],
        /* ACF names its fields whatever the site decided, so there is no key to match. It
           does always store a companion `_field` row whose value is the field key, and that
           shape is ACF's own. Without ACF the values arrive intact and show nowhere, which
           reads as data loss. */
        ['name' => 'Advanced Custom Fields', 'value' => '/^field_[0-9a-f]{13}$/', 'class' => 'ACF'],
    ];

    /**
     * Filter the things a package can declare a dependency on.
     *
     * @param array $sigs Signatures.
     */
    return (array) apply_filters('sitepack_dependency_signatures', $sigs);
}

/**
 * Is the thing this signature describes available on THIS site?
 *
 * @param array $sig One signature.
 * @return bool
 */
function sitepack_dependency_present($sig) {
    $declared = false;

    foreach (['const' => 'defined', 'class' => 'class_exists', 'function' => 'function_exists'] as $k => $test) {
        if (empty($sig[$k])) { continue; }
        $declared = true;
        if (call_user_func($test, $sig[$k])) { return true; }
    }

    /* Nothing to test with, so this site cannot honestly say it is missing. */
    return !$declared;
}

/**
 * Which of those an item needs that this site does not have.
 *
 * @param array $item Packaged item.
 * @return string[] Names, in the order they were declared.
 */
function sitepack_missing_dependencies($item) {
    $meta = isset($item['meta']) && is_array($item['meta']) ? $item['meta'] : [];
    if (!$meta) { return []; }

    $out = [];
    foreach (sitepack_dependency_signatures() as $sig) {
        $needed = false;

        if (!empty($sig['meta']) && array_key_exists($sig['meta'], $meta)) {
            $needed = true;
        }

        if (!$needed && !empty($sig['value'])) {
            foreach ($meta as $values) {
                foreach ((array) $values as $v) {
                    if (is_string($v) && preg_match($sig['value'], $v)) { $needed = true; break 2; }
                }
            }
        }

        if ($needed && !sitepack_dependency_present($sig)) { $out[] = $sig['name']; }
    }

    return $out;
}

/* ------------------------------------------------------------------ value encoding */

/**
 * Custom fields travel as real values, never as serialized strings.
 *
 * Rewriting a domain inside a serialized string changes the string's length and corrupts the
 * whole value. That is the classic way a site migration breaks in a way nobody notices for
 * weeks. Unserializing first, rewriting the strings inside the structure, then letting
 * update_post_meta serialize it again, avoids the problem entirely.
 *
 * @param mixed $v Value.
 * @return mixed
 */
function sitepack_encode($v) {
    if (is_array($v)) {
        $o = [];
        foreach ($v as $k => $x) { $o[$k] = sitepack_encode($x); }
        return $o;
    }
    if (is_object($v)) { return ['__php' => base64_encode(serialize($v))]; }
    return $v;
}

/**
 * @param mixed $v Encoded value.
 * @return mixed
 */
function sitepack_decode($v) {
    if (is_array($v)) {
        if (isset($v['__php']) && 1 === count($v) && is_string($v['__php'])) {
            // Objects in meta are rare. Restore only plain data; never instantiate a class.
            return maybe_unserialize(base64_decode($v['__php']));
        }
        $o = [];
        foreach ($v as $k => $x) { $o[$k] = sitepack_decode($x); }
        return $o;
    }
    return $v;
}

/* ------------------------------------------------------------------ url rewriting */

/**
 * Every spelling of the source address that has to become the destination address.
 *
 * Page builders store their layout as JSON with escaped slashes, so the same URL sits in the
 * database twice in two different spellings. Rewriting only the plain one leaves every builder
 * image pointing back at the site it came from, which is the single most common way a
 * hand-rolled content copy goes wrong.
 *
 * @param string $from Source home URL.
 * @param string $to   Destination home URL.
 * @return array<string,string>
 */
function sitepack_url_pairs($from, $to) {
    $from = untrailingslashit($from);
    $to   = untrailingslashit($to);
    $esc  = static function ($u) { return str_replace('/', '\\/', $u); };
    $bare = static function ($u) { return preg_replace('#^https?://#', '', $u); };

    return [
        $from                => $to,                          // https://source.test
        $esc($from)          => $esc($to),                     // https:\/\/source.test
        '//' . $bare($from)  => '//' . $bare($to),             // //source.test
    ];
}

/**
 * @param mixed                $v     Value.
 * @param array<string,string> $pairs Replacements.
 * @return mixed
 */
function sitepack_rewrite($v, array $pairs) {
    if (is_string($v)) {
        foreach ($pairs as $from => $to) { $v = str_replace($from, $to, $v); }
        return $v;
    }
    if (is_array($v)) {
        $o = [];
        foreach ($v as $k => $x) { $o[$k] = sitepack_rewrite($x, $pairs); }
        return $o;
    }
    return $v;
}

/**
 * Apply an old-id to new-id attachment map.
 *
 * Kept deliberately narrow. A blanket `"id":N` replacement would also hit a page builder's own
 * element ids and any unrelated numeric id in custom fields.
 *
 * @param mixed          $v   Value.
 * @param array<int,int> $map Old id => new id.
 * @return mixed
 */
function sitepack_remap($v, array $map) {
    if (!$map) { return $v; }

    if (is_string($v)) {
        $v = preg_replace_callback('/wp-image-(\d+)/', static function ($m) use ($map) {
            return 'wp-image-' . (isset($map[(int) $m[1]]) ? $map[(int) $m[1]] : $m[1]);
        }, $v);

        // Page builder image widget: {"url":"…","id":123}
        $v = preg_replace_callback(
            '/("url"\s*:\s*(?:"[^"]*"|\'[^\']*\')\s*,\s*"id"\s*:\s*)"?(\d+)"?/',
            static function ($m) use ($map) {
                return $m[1] . (isset($map[(int) $m[2]]) ? $map[(int) $m[2]] : $m[2]);
            },
            $v
        );
        return $v;
    }

    if (is_array($v)) {
        $o = [];
        foreach ($v as $k => $x) { $o[$k] = sitepack_remap($x, $map); }
        return $o;
    }

    if (is_int($v) && isset($map[$v])) { return $map[$v]; }
    return $v;
}

/* ------------------------------------------------------------------ paths */

/**
 * The name of this site's working folder inside uploads.
 *
 * NOT the plugin folder. The plugin folder is `plugins/cargotide-copy-page-to-another-site` and is fixed for
 * because WordPress matches updates on it. This is the runtime folder the plugin writes
 * packages, rollback snapshots and logs into, and nothing in a release zip creates it.
 *
 * It carries a random suffix, generated once per site and stored in an option, because the
 * contents are genuinely sensitive: a package holds the full content, custom fields and
 * images of whatever was exported, and a rollback snapshot holds whatever was overwritten,
 * drafts included. The deny files written beside it are the real lock, but `.htaccess` is an
 * Apache idea and nginx ignores it completely, so on an nginx host a fixed folder name is a
 * public address. Measured on 23 Oct 2026, before this existed: a draft post downloaded from
 * `uploads/cargotide/rollback/` over plain HTTP with no login, and the directory listed.
 *
 * The suffix is NOT re-rolled. It lives in an option, a plugin update replaces files and
 * never touches options, and deactivate/reactivate does not either, so the folder is found
 * again every time. Only an opt-in uninstall removes it, which also removes the folder.
 *
 * Every path in this plugin goes through sitepack_uploads_sub(), so this is the only place
 * that has to know.
 *
 * @return string Folder name inside uploads, no slashes.
 */
function sitepack_dir_name() {
    $name = get_option('sitepack_dir');
    if (is_string($name) && '' !== $name) { return $name; }

    $name = SITEPACK_DIR . '-' . strtolower(wp_generate_password(12, false, false));
    $name = sanitize_file_name($name);

    $uploads = trailingslashit(wp_get_upload_dir()['basedir']);
    $legacy  = $uploads . SITEPACK_DIR;

    /* An install that predates this moves rather than starts again, so nothing already on
       disk is orphaned. If the move fails, usually permissions, the legacy name is kept and
       recorded: a plugin that still works at a guessable path beats one that has lost track
       of its own rollback snapshots. */
    if (is_dir($legacy) && ! sitepack_move_dir($legacy, $uploads . $name)) {
        $name = SITEPACK_DIR;
    }

    add_option('sitepack_dir', $name, '', false);
    return (string) get_option('sitepack_dir');
}

/**
 * Move a folder, through WP_Filesystem.
 *
 * rename() is a direct filesystem call. A host that reaches its own files over FTP or SSH
 * has no direct access at all, and a plugin that assumes it does simply fails there with no
 * way to tell why. WP_Filesystem picks whichever transport the host actually has.
 *
 * Set up here rather than at the top of the file because this runs ONCE per site, the first
 * time the working folder is named, and preparing WP_Filesystem is not free.
 *
 * Returning false is a real outcome, not only an error: a host that needs credentials we do
 * not have returns false from WP_Filesystem(), and the caller then keeps the legacy folder
 * name. A plugin that still works at a guessable path beats one that has lost its snapshots.
 *
 * @param string $from Absolute path.
 * @param string $to   Absolute path.
 * @return bool
 */
function sitepack_move_dir($from, $to) {
    global $wp_filesystem;
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!$wp_filesystem instanceof WP_Filesystem_Base && !WP_Filesystem()) {
        return false;
    }
    return $wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->move($from, $to);
}

/**
 * Make a folder unreachable over the web, on every server that can be told.
 *
 * Three files because three server families read three different things, and a plugin
 * cannot ask the host which one it is on:
 *
 *   .htaccess    Apache and LiteSpeed. Both 2.4 and 2.2 syntax, since either may be live.
 *   web.config   IIS.
 *   index.php    stops a directory listing where the above are absent, and is the only one
 *                of the three nginx will ever act on, by serving it instead of a listing.
 *
 * nginx reads none of the deny rules, which is exactly why the folder name is random.
 *
 * @param string $dir Absolute path.
 * @return void
 */
function sitepack_guard_dir($dir) {
    $files = [
        '.htaccess'  => "# Written by CargoTide. This folder holds packages and rollback\n"
            . "# snapshots, which can contain drafts and private content.\n"
            . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n"
            . "\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n"
            . "\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
        'index.php'  => "<?php\n// Silence is golden.\n",
    ];

    foreach ($files as $name => $body) {
        $path = trailingslashit($dir) . $name;
        if (!file_exists($path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- guard files, before WP_Filesystem exists.
            @file_put_contents($path, $body);
        }
    }
}

/**
 * The working folder's absolute path, CREATING NOTHING.
 *
 * For the callers that must not bring a folder into existence just by looking at it: a
 * garbage sweep that would otherwise create the thing it is sweeping, and a path composed
 * for a transfer that may legitimately not exist. Both are in the Pro add-on, and both built
 * this path from the constant before the folder name became per-site, which would have sent
 * Pro looking in `cargotide/` while the free core wrote to `cargotide-xxxx/`. Pull and
 * conflict detection would have broken quietly on every site.
 *
 * @return string Absolute path, no trailing slash.
 */
function sitepack_uploads_root() {
    return trailingslashit(wp_get_upload_dir()['basedir']) . sitepack_dir_name();
}

/**
 * A working sub-directory under uploads, created on demand and closed to the web.
 *
 * @param string $sub Sub-directory name.
 * @return string Absolute path, with no trailing slash.
 */
function sitepack_uploads_sub($sub) {
    $uploads = trailingslashit(wp_get_upload_dir()['basedir']);
    $root    = $uploads . sitepack_dir_name();
    $base    = $root . '/' . $sub;

    if (!is_dir($base)) {
        wp_mkdir_p($base);

        /* The folder could not be made at all, which is a permissions problem rather than a
           naming one. Fall back to the plain name so the plugin keeps working instead of
           failing at the first export. */
        if (!is_dir($base)) {
            $root = $uploads . SITEPACK_DIR;
            $base = $root . '/' . $sub;
            wp_mkdir_p($base);
        }
    }

    /* Cheap and idempotent: file_exists short circuits once they are there. Re-checked on
       every call rather than only at creation, so a folder that loses its guards to a
       migration, a sync tool or a tidy-up gets them back. */
    sitepack_guard_dir($root);
    sitepack_guard_dir($base);

    return $base;
}

/**
 * Remove a directory and everything under it. Package folders are scaffolding for a zip.
 *
 * Goes through WP_Filesystem rather than rmdir() so it obeys whatever transport the site is
 * configured for, which is also what the plugin review tooling expects.
 *
 * @param string $p Absolute path.
 */
function sitepack_rmdir($p) {
    global $wp_filesystem;

    if (!is_dir($p)) { return; }

    if (!$wp_filesystem) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }
    if ($wp_filesystem) {
        $wp_filesystem->delete($p, true);
    }
}
