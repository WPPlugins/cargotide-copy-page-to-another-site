<?php
/**
 * Reading a package, saying exactly what it would change, and applying it.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Read a package folder and report what applying it would do.
 *
 * The preview runs the same target resolution the apply runs, so it cannot disagree with the
 * result. That matters more than it sounds: a preview that is generated separately is a preview
 * that will eventually lie.
 *
 * @param string $dir Extracted package folder.
 * @return array|WP_Error
 */
function sitepack_plan($dir) {
    sitepack_id_pass_reset();
    sitepack_media_index_reset();

    $manifest = json_decode((string) @file_get_contents($dir . '/manifest.json'), true);
    if (!is_array($manifest)) {
        return new WP_Error('sitepack_manifest', __('This does not look like a CargoTide package: no readable manifest.', 'cargotide-copy-page-to-another-site'));
    }
    if ((int) (isset($manifest['format']) ? $manifest['format'] : 0) !== SITEPACK_FORMAT) {
        return new WP_Error('sitepack_format', sprintf(
            /* translators: 1: format found in the package, 2: format this site expects. */
            __('Package format %1$s, this site expects %2$s. Update CargoTide on one side or the other.', 'cargotide-copy-page-to-another-site'),
            isset($manifest['format']) ? $manifest['format'] : '?',
            SITEPACK_FORMAT
        ));
    }

    $plan = ['manifest' => $manifest, 'items' => [], 'media' => [], 'options' => [], 'warnings' => []];

    if (untrailingslashit(isset($manifest['source']) ? $manifest['source'] : '') === untrailingslashit(home_url())) {
        $plan['warnings'][] = __('This package was built on this same site. Applying it is a round trip, which is useful only as a self test.', 'cargotide-copy-page-to-another-site');
    }

    $basedir = trailingslashit(wp_get_upload_dir()['basedir']);
    $media   = json_decode((string) @file_get_contents($dir . '/media/media.json'), true);
    $media   = is_array($media) ? $media : [];

    /* The id pass is primed with the images before anything else is decided, because that is
       the order the apply WRITES in and therefore the order MySQL's counter sees. An image
       kept at the sending site's id goes in with an explicit id that is usually far above
       this site's counter, and inserting above AUTO_INCREMENT raises it, so content decided
       beforehand is promised an id that no longer exists by the time it is created. The calls
       are idempotent, so the reporting loop below asks again and gets the same answers. */
    foreach ($media as $m) {
        if (!sitepack_attachment_here($m, $dir)) {
            sitepack_plan_new_id((int) $m['id'], true);
        }
    }

    /* Resolved first, although the items are reported second, because whether the files
       are going to be touched at all depends on whether any content is. */
    $items   = sitepack_read_items($dir);
    $decided = [];
    $writes  = 0;
    $needs   = [];   // plugin name => how many items in this package were built with it
    foreach ($items as $item) {
        $decided[$item['uid']] = sitepack_resolve_item($item);
        if ('skip' !== $decided[$item['uid']]['mode']) { $writes++; }
    }

    foreach ($media as $m) {
        $packed = $dir . '/media/files/' . (isset($m['file']) ? $m['file'] : '');
        $here   = $basedir . (isset($m['file']) ? $m['file'] : '');

        if (!$writes && $items) {
            $state = __('left alone, nothing in this package is being written', 'cargotide-copy-page-to-another-site');
        } elseif (!is_file($packed)) {
            $state = __('missing from the package', 'cargotide-copy-page-to-another-site');
        } elseif (!is_file($here)) {
            $state = __('new file', 'cargotide-copy-page-to-another-site');
        } elseif (md5_file($packed) === md5_file($here)) {
            $state = __('identical', 'cargotide-copy-page-to-another-site');
        } else {
            $state = __('differs, will be refreshed in place', 'cargotide-copy-page-to-another-site');
        }

        $twins = sitepack_attachment_twins($m, $dir);
        $here  = $twins ? (int) $twins[0] : 0;
        $held  = get_post($m['id']);
        $clash = false;
        if ($here && (int) $here === (int) $m['id']) {
            /* translators: %d: attachment id, the same on both sites. */
            $idst = sprintf(__('%d, already this attachment', 'cargotide-copy-page-to-another-site'), (int) $m['id']);
        } elseif ($here) {
            /* translators: 1: attachment id on this site, 2: attachment id on the sending site. */
            $idst = sprintf(__('%1$d, this site already holds this file under its own id, not %2$d', 'cargotide-copy-page-to-another-site'), (int) $here, (int) $m['id']);
        } else {
            $pick = sitepack_plan_new_id((int) $m['id'], true);
            if ('same' === $pick['newid_by']) {
                /* translators: %d: attachment id, the same on both sites. */
                $idst = sprintf(__('%d, the sending site\'s id, free here', 'cargotide-copy-page-to-another-site'), $pick['newid']);
            } elseif ('taken' === $pick['newid_by']) {
                /* translators: 1: the id this site will use, 2: post type holding the sender's id. */
                $idst  = sprintf(__('%1$d, the sending site\'s id is taken here by a %2$s', 'cargotide-copy-page-to-another-site'),
                    $pick['newid'], $held ? $held->post_type : '');
                $clash = true;
            } else {
                /* translators: %d: this site's next id. */
                $idst = sprintf(__('%d, this site\'s next', 'cargotide-copy-page-to-another-site'), $pick['newid']);
            }
        }

        /* Say so when this site holds the same picture more than once, because the apply is
           about to merge them and that is a deletion the owner should read before it runs. */
        if (count($twins) > 1) {
            $extra  = array_slice($twins, 1);
            $keeps  = [];
            foreach ($extra as $t) { if (sitepack_attachment_refs($t)) { $keeps[] = (int) $t; } }
            $idst .= '  ' . sprintf(
                /* translators: 1: how many copies exist, 2: the id being kept, 3: the others. */
                __('[this site holds %1$d copies of this picture: keeping %2$d, merging %3$s]', 'cargotide-copy-page-to-another-site'),
                count($twins), (int) $here, implode(', ', array_map(static function ($t) { return '#' . (int) $t; }, $extra)));
            if ($keeps) {
                $idst .= '  ' . sprintf(
                    /* translators: %s: the ids that are still referenced. */
                    __('[%s still referenced, so their rows stay]', 'cargotide-copy-page-to-another-site'),
                    implode(', ', array_map(static function ($t) { return '#' . (int) $t; }, $keeps)));
            }
        }

        $plan['media'][] = [
            'id' => $m['id'], 'file' => $m['file'], 'state' => $state, 'id_state' => $idst,
        ];
        if ($clash) {
            $plan['warnings'][] = sprintf(
                /* translators: 1: attachment id, 2: post type occupying it. */
                __('Attachment id %1$s is taken by a %2$s on this site, so that image is renumbered and every reference to it is rewritten.', 'cargotide-copy-page-to-another-site'),
                $m['id'], $held->post_type
            );
        }
    }

    foreach ($items as $item) {
        $row   = $decided[$item['uid']];
        $words = sitepack_resolve_words($row);

        $plan['items'][] = [
            'id'      => $item['id'],
            'id_here' => $words['id_here'],
            'uid'     => $item['uid'],
            'type'    => $item['post']['post_type'],
            'title'   => $item['post']['post_title'],
            'action'  => $words['action'],
            'matched' => $words['matched'],
            'address' => $words['address'],
            'status'  => $words['status'],
            'date'    => $words['date'],
            'meta'    => count($item['meta']),
            /* Carried by a parent rather than chosen. Shown so the dry run accounts for every
               row that is about to be written, including the ones nobody ticked. */
            'child'   => !empty($item['parent_uid']),
            'carried' => empty($item['parent_uid'])
                ? ''
                : __('with its parent', 'cargotide-copy-page-to-another-site'),
        ];
        /* Claiming the sending site's id spends every id below it, permanently. That is a
           legitimate choice and it is the point of the setting, but it is not something to
           discover afterwards, so the dry run says how many. */
        if ('same' === (isset($row['newid_by']) ? $row['newid_by'] : '')) {
            /* A peek, not an allocation. This asks what this site's numbering would have done
               in order to say what the choice costs; spending an id to answer it would push
               the next item's prediction one too high. */
            $free = ['newid' => sitepack_id_peek()];
            if ($row['newid'] > $free['newid']) {
                $plan['warnings'][] = sprintf(
                    /* translators: 1: first id skipped, 2: last id skipped, 3: how many. */
                    __('Taking the sending site\'s ids means %1$d to %2$d are never used on this site, %3$d in all. Change "Id for content arriving for the first time" if you would rather this site kept its own numbering.', 'cargotide-copy-page-to-another-site'),
                    $free['newid'],
                    $row['newid'] - 1,
                    $row['newid'] - $free['newid']
                );
            }
        }

        if ('existing' === (string) sitepack_get_option('sitepack_new_terms')) {
            $missing = sitepack_missing_terms($item);
            if ($missing) {
                $plan['warnings'][] = sprintf(
                    /* translators: 1: content title, 2: comma separated term names. */
                    __('"%1$s" uses categories or tags this site does not have, and this site is set not to create them, so it arrives without: %2$s.', 'cargotide-copy-page-to-another-site'),
                    $item['post']['post_title'],
                    implode(', ', $missing)
                );
            }
        }

        /* Counted across the whole package and reported once at the end, rather than the
           same sentence repeated against forty rows. */
        foreach (sitepack_missing_dependencies($item) as $dep) {
            $needs[$dep] = isset($needs[$dep]) ? $needs[$dep] + 1 : 1;
        }

        if (!post_type_exists($item['post']['post_type'])) {
            $plan['warnings'][] = sprintf(
                /* translators: %s: post type name. */
                __('The content type "%s" is not registered here. Whatever provides it must be active before you apply this.', 'cargotide-copy-page-to-another-site'),
                $item['post']['post_type']
            );
        }
    }

    foreach ($needs as $dep => $count) {
        $plan['warnings'][] = sprintf(
            /* translators: 1: plugin name, 2: how many items in the package need it. */
            _n(
                '%1$s is not active on this site, and %2$d item in this package was built with it. It will arrive intact, and will not render until %1$s is active here.',
                '%1$s is not active on this site, and %2$d items in this package were built with it. They will arrive intact, and will not render until %1$s is active here.',
                $count,
                'cargotide-copy-page-to-another-site'
            ),
            $dep,
            $count
        );
    }

    $options = json_decode((string) @file_get_contents($dir . '/options.json'), true);
    $options = is_array($options) ? $options : [];
    foreach ($options as $name => $val) {
        $plan['options'][] = [
            'name'  => $name,
            'state' => sitepack_option_state($name, $val),
        ];
    }

    /**
     * Filter the rows of a dry run before it is shown.
     *
     * An add-on adds a column here, for instance a conflict warning comparing the packaged
     * item against `_sitepack_pushed_at` on the target. Passthrough by default: this is a
     * report, so anything added must describe what will happen, never change it.
     *
     * @param array  $plan The plan: manifest, items, media, options, warnings.
     * @param string $dir  The extracted package folder.
     */
    return (array) apply_filters('sitepack_plan_rows', $plan, $dir);
}

/**
 * Every item in a package, parents ahead of their children.
 *
 * Both the dry run and the apply read the package through this, so the two cannot disagree
 * about what is in it or about the order it will be written in.
 *
 * @param string $dir Extracted package folder.
 * @return array[]
 */
function sitepack_read_items($dir) {
    $items = [];
    foreach ((array) glob($dir . '/items/*.json') as $f) {
        $item = json_decode((string) file_get_contents($f), true);
        if (is_array($item)) { $items[] = $item; }
    }
    return sitepack_order_items($items);
}

/**
 * @param string $name Option name.
 * @param mixed  $val  Encoded packaged value.
 * @return string
 */
function sitepack_option_state($name, $val) {
    if (in_array($name, sitepack_option_never(), true)) {
        return __('refused, protected on this site', 'cargotide-copy-page-to-another-site');
    }
    if (!sitepack_option_permitted($name)) {
        return __('refused, not listed for any content type here', 'cargotide-copy-page-to-another-site');
    }
    $cur = get_option($name);
    if (false === $cur) { return __('new', 'cargotide-copy-page-to-another-site'); }
    return maybe_serialize($cur) === maybe_serialize(sitepack_decode($val))
        ? __('identical', 'cargotide-copy-page-to-another-site')
        : __('differs, will be overwritten', 'cargotide-copy-page-to-another-site');
}

/**
 * Whether this site allows an option to be written by an import at all.
 *
 * Checked here as well as when packaging, so a hand-edited package cannot write an option the
 * receiving site never agreed to.
 *
 * @param string $name Option name.
 * @return bool
 */
function sitepack_option_permitted($name) {
    if (in_array($name, sitepack_option_never(), true)) { return false; }

    foreach (get_post_types(['show_ui' => true]) as $type) {
        if (in_array($name, sitepack_options_for($type), true)) { return true; }
    }
    return false;
}

/**
 * Find the post an item is the same content as: by uid, then by type and address.
 *
 * TWO rules, and there used to be a third. The third matched on the raw post id, and it was
 * right only for the case it was written against: a pair of sites where one began life as a
 * copy of the other, so the numbering still lines up. On two sites built independently, page
 * 412 here and page 412 there are unrelated pages that happen to share a number, and the rule
 * overwrote one with the other while the dry run reported a cheerful "update #412".
 *
 * It was also earning almost nothing. After a migration the slug matches too, so rule 2 fires
 * first and reaches the same post; the id rule only ever decided the cases where the slug
 * DISAGREED, which is exactly the set of cases where the two are not the same content.
 *
 * @param array $item Packaged item.
 * @return array{id:int,by:string} by is 'uid', 'slug', or '' when nothing matched.
 */
function sitepack_match_target($item) {
    global $wpdb;

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- meta_value lookup, no core API for it.
    $id = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sitepack_uid' AND meta_value = %s LIMIT 1",
        $item['uid']
    ));
    // phpcs:enable
    if ($id && get_post($id)) { return ['id' => $id, 'by' => 'uid']; }

    /* WP_Query IGNORES an empty `name`, so with one this stops being a lookup: it returns the
       newest post of that type, the caller treats it as a match, and the arriving item is
       written OVER an unrelated page. WordPress leaves post_name empty on every draft and
       drafts are pushable from the UI, so a single tick was enough. Seen on 30 Nov 2026,
       where a packaged draft landed on a published Support Policy page; the rollback
       snapshot was the only evidence it had happened. No slug means no slug match. */
    if ('' === (string) $item['post']['post_name']) { return ['id' => 0, 'by' => '']; }

    $by_slug = get_posts([
        'post_type'   => $item['post']['post_type'],
        'name'        => $item['post']['post_name'],
        'post_status' => 'any',
        'numberposts' => 1,
        'fields'      => 'ids',
    ]);
    if ($by_slug) { return ['id' => (int) $by_slug[0], 'by' => 'slug']; }

    return ['id' => 0, 'by' => ''];
}

/**
 * Repoint custom fields that name another piece of content by its id on the sending site.
 *
 * Two sites number their content independently, so a stored post id means nothing on the
 * other one. Until this existed the plugin simply did not rewrite them: it survived by
 * accident whenever the sending site's id happened to be free here and was claimed, and
 * broke silently whenever it was not. Letting this site keep its own numbering, which is now
 * the default, would have made that break every time, so the two changes belong together.
 *
 * Deliberately a DECLARED list rather than every number in sight. A blanket rule hits page
 * builder element ids, menu orders and anything else that is a number but not a post, which
 * is the same reason sitepack_remap() recognises two shapes instead of matching digits. Add
 * a key with the filter in sitepack_post_id_meta_keys().
 *
 * @param int[]          $ids  Post ids on this site that were just written.
 * @param array<int,int> $pmap Id on the sending site => id here.
 * @return int How many meta rows were changed.
 */
function sitepack_remap_post_ids($ids, array $pmap) {
    if (!$ids || !$pmap) { return 0; }

    $keys = sitepack_post_id_meta_keys();
    if (!$keys) { return 0; }

    $fixed = 0;
    foreach ($ids as $id) {
        foreach ($keys as $key) {
            foreach ((array) get_post_meta($id, $key) as $old) {
                $new = sitepack_repoint($old, $pmap);
                if ($new === $old) { continue; }
                update_post_meta($id, $key, wp_slash($new), wp_slash($old));
                $fixed++;
            }
        }
    }
    return $fixed;
}

/**
 * Repoint page builder wrapper selectors that name a post by its id on the sending site.
 *
 * Elementor scopes a page's own CSS with `.elementor-<post id>`, and the editor shows the
 * author that selector, so hand written page CSS fills up with it. The number is the SENDING
 * site's. This site numbers its content independently, so every one of those rules addresses
 * a wrapper that does not exist here. Nothing errors and nothing is missing: the markup
 * arrives whole, the stylesheet arrives whole, and the page quietly ignores most of its own
 * layout. A three column pricing grid stacks, a list keeps its bullets, and the import
 * reports success.
 *
 * It is not a rare shape. On the site this was found on, 19 of 31 pages with page settings
 * carried it, including the home page and every product page; one product page held 163 such
 * rules, 59% of its CSS, and that is exactly how many rules were dead after a push.
 *
 * Deliberately narrow, for the reason given in sitepack_remap_post_ids(): only
 * `elementor-<id>` and `elementor-page-<id>`, only where that id belongs to an item in THIS
 * package, and never where another digit follows, so `elementor-49161` is left alone.
 * `elementor-element-<uid>` cannot collide, because a uid never follows the first hyphen.
 * An id with no entry in the map names content that was not sent, so it is left exactly as
 * it is, which is the same bargain sitepack_repoint() makes.
 *
 * Must run BEFORE the builder cache is rebuilt. Elementor compiles this text into the page's
 * stylesheet, so rebuilding first would write the sending site's number into the file and
 * the correction would never reach the browser.
 *
 * @param int[]          $ids  Post ids on this site that were just written.
 * @param array<int,int> $pmap Id on the sending site => id here.
 * @return int How many meta rows were changed.
 */
function sitepack_remap_builder_scopes($ids, array $pmap) {
    if (!$ids || !$pmap) { return 0; }

    /**
     * Filter the custom fields searched for builder wrapper selectors.
     *
     * These hold text an author wrote by hand, which is why a declared list is possible at
     * all: a blanket sweep of every field would rewrite numbers that only look like ids.
     *
     * @param string[] $keys Meta keys.
     */
    $keys = (array) apply_filters(
        'sitepack_builder_scope_meta_keys',
        ['_elementor_page_settings', '_elementor_data']
    );
    if (!$keys) { return 0; }

    $fixed = 0;
    foreach ($ids as $id) {
        foreach ($keys as $key) {
            $vals    = (array) get_post_meta($id, $key);
            $out     = [];
            $changed = 0;
            foreach ($vals as $old) {
                $new = sitepack_rescope_builder($old, $pmap);
                if ($new !== $old) { $changed++; }
                $out[] = $new;
            }
            if (!$changed) { continue; }

            /* Written back through sitepack_add_meta_raw(), NEVER update_post_meta(), for the
               reason that function's own docblock gives: Elementor registers a register_meta()
               sanitize callback on these two keys that runs wp_kses_post() whenever the acting
               user lacks unfiltered_html, and a pairing-key push has no user at all, so it
               always fires. It turns every `>` in a page's custom CSS into `&gt;`, and a
               browser discards the WHOLE rule it appears in. The import itself had always
               avoided that; rewriting with update_post_meta() put it straight back, and the
               three column pricing grid on the page this was built for collapsed to one
               column because `#pw > .e-con` was one of the 19 rules destroyed.

               Delete and re-add rather than update, because the raw writer is an add. The
               values are collected first so their order and count survive the round trip. */
            delete_post_meta($id, $key);
            foreach ($out as $v) { sitepack_add_meta_raw($id, $key, $v); }
            $fixed += $changed;
        }
    }
    return $fixed;
}

/**
 * One stored value, with every sending-site builder wrapper id in it swapped for the id here.
 *
 * Walks arrays because `_elementor_page_settings` is stored as one, and the custom CSS sits
 * a level down inside it.
 *
 * @param mixed          $v    Stored value.
 * @param array<int,int> $pmap Id on the sending site => id here.
 * @return mixed
 */
function sitepack_rescope_builder($v, array $pmap) {
    if (is_array($v)) {
        $out = [];
        foreach ($v as $k => $x) { $out[$k] = sitepack_rescope_builder($x, $pmap); }
        return $out;
    }
    if (!is_string($v) || false === strpos($v, 'elementor-')) { return $v; }

    return preg_replace_callback(
        '/\belementor-(page-)?(\d+)(?!\d)/',
        static function ($m) use ($pmap) {
            $old = (int) $m[2];
            return isset($pmap[$old]) ? 'elementor-' . $m[1] . $pmap[$old] : $m[0];
        },
        $v
    );
}

/**
 * One stored value, with every sending-site post id in it swapped for the id here.
 *
 * Handles a bare id, a list of them and a comma separated string, because all three are in
 * use in the wild for the same job. An id with no entry in the map is left exactly as it is:
 * it points at content that was not in this package, and a guess would be worse than a stale
 * number somebody can see.
 *
 * @param mixed          $v    Stored value.
 * @param array<int,int> $pmap Id on the sending site => id here.
 * @return mixed
 */
function sitepack_repoint($v, array $pmap) {
    if (is_array($v)) {
        $out = [];
        foreach ($v as $k => $x) { $out[$k] = sitepack_repoint($x, $pmap); }
        return $out;
    }

    if (is_int($v) || (is_string($v) && ctype_digit(trim($v)) && '' !== trim($v))) {
        $n = (int) $v;
        return isset($pmap[$n]) ? (is_int($v) ? $pmap[$n] : (string) $pmap[$n]) : $v;
    }

    if (is_string($v) && preg_match('/^\s*\d+(\s*,\s*\d+)+\s*$/', $v)) {
        $parts = array_map(static function ($p) use ($pmap) {
            $n = (int) trim($p);
            return isset($pmap[$n]) ? $pmap[$n] : $n;
        }, explode(',', $v));
        return implode(',', $parts);
    }

    return $v;
}

/**
 * Terms an item carries that this site does not have, by name.
 *
 * Only meaningful when `sitepack_new_terms` is `existing`; the dry run uses it to name what
 * will be left off, so that choice is visible before it is applied rather than in the log
 * afterwards.
 *
 * @param array $item Packaged item.
 * @return string[] Term names.
 */
function sitepack_missing_terms($item) {
    $out = [];
    foreach ((array) (isset($item['terms']) ? $item['terms'] : []) as $tax => $terms) {
        if (!taxonomy_exists($tax)) { continue; }
        foreach ((array) $terms as $t) {
            if (!get_term_by('slug', $t['slug'], $tax)) { $out[] = $t['name']; }
        }
    }
    return array_values(array_unique($out));
}

/**
 * The post an item should replace.
 *
 * Kept with its original signature because it is the shape an add-on already calls. Anything
 * that needs to know HOW the match was made, or what this site has decided to do about it,
 * wants sitepack_resolve_item() instead.
 *
 * @param array $item Packaged item.
 * @return int Post id, or 0 to create.
 */
function sitepack_find_target($item) {
    $match = sitepack_match_target($item);
    return (int) $match['id'];
}

/**
 * Everything this site has decided about one packaged item, in one place.
 *
 * The dry run and the apply both read this, so the report and the act cannot disagree. That
 * matters more here than anywhere else in the plugin: the dry run is the only thing standing
 * between somebody and an overwritten live page, and a dry run that is merely usually right
 * is worse than none, because it is trusted.
 *
 * @param array $item Packaged item.
 * @return array{id:int,by:string,mode:string,status:string,status_by:string}
 *         mode is create|update|copy|skip, status_by is new|kept|sent|forced.
 */
function sitepack_resolve_item($item) {
    $match  = sitepack_match_target($item);
    $sent   = isset($item['post']['post_status']) ? (string) $item['post']['post_status'] : 'draft';
    $forced = !empty($item['status_forced']);

    $sent_slug = isset($item['post']['post_name']) ? (string) $item['post']['post_name'] : '';
    $sent_date = isset($item['post']['post_date']) ? (string) $item['post']['post_date'] : '';

    if (!$match['id']) {
        /* Nothing here to keep, so the address and the date are whatever was sent and the
           only open question is the id. sitepack_plan_new_id() answers it without writing. */
        $newid = sitepack_plan_new_id((int) $item['id'], false);

        return array_merge([
            'id'        => 0,
            'by'        => '',
            'mode'      => 'create',
            'status'    => $sent,
            'status_by' => 'new',
            'slug'      => $sent_slug,
            'slug_by'   => 'new',
            'date'      => $sent_date,
            'date_by'   => 'new',
        ], $newid);
    }

    $mode = (string) sitepack_get_option('sitepack_on_exists');

    if ('skip' === $mode) {
        $out = [
            'mode'      => 'skip',
            'status'    => (string) get_post_status($match['id']),
            'status_by' => 'kept',
        ];
    } elseif ('copy' === $mode) {
        /* A copy is a draft, always. The point of this choice is that nothing the package
           carries becomes visible to anybody until a person here has looked at it. */
        $out = ['mode' => 'copy', 'status' => 'draft', 'status_by' => 'new'];
    } elseif ('keep' === (string) sitepack_get_option('sitepack_update_status') && !$forced) {
        /* The default, and the accident it exists to stop: a draft on the sending site
           quietly unpublishing a live page here. A status somebody DELIBERATELY set for this
           push is a different thing and still travels, which is what $forced records; the dry
           run names it, so this site sees it coming rather than discovering it afterwards. */
        $out = [
            'mode'      => 'update',
            'status'    => (string) get_post_status($match['id']),
            'status_by' => 'kept',
        ];
    } else {
        $out = ['mode' => 'update', 'status' => $sent, 'status_by' => $forced ? 'forced' : 'sent'];
    }

    /* The address and the date of the post ALREADY HERE, which is what both settings default
       to keeping. A copy is a new post, so neither applies to it: it takes what was sent. */
    if ('copy' === $out['mode']) {
        $out['slug']    = $sent_slug;
        $out['slug_by'] = 'new';
        $out['date']    = $sent_date;
        $out['date_by'] = 'new';
        $out           += sitepack_plan_new_id((int) $item['id'], false);
    } elseif ('skip' === $out['mode']) {
        $here           = get_post($match['id']);
        $out['slug']    = $here ? $here->post_name : $sent_slug;
        $out['slug_by'] = 'kept';
        $out['date']    = $here ? $here->post_date : $sent_date;
        $out['date_by'] = 'kept';
        $out['newid']   = (int) $match['id'];
        $out['newid_by'] = 'here';
    } else {
        $here = get_post($match['id']);

        if ('keep' === (string) sitepack_get_option('sitepack_update_slug') && $here) {
            $out['slug']    = $here->post_name;
            $out['slug_by'] = 'kept';
        } else {
            $out['slug']    = $sent_slug;
            $out['slug_by'] = 'sent';
        }

        $date = (string) sitepack_get_option('sitepack_update_date');
        if ('now' === $date) {
            $out['date']    = current_time('mysql');
            $out['date_by'] = 'now';
        } elseif ('keep' === $date && $here) {
            $out['date']    = $here->post_date;
            $out['date_by'] = 'kept';
        } else {
            $out['date']    = $sent_date;
            $out['date_by'] = 'sent';
        }

        $out['newid']    = (int) $match['id'];
        $out['newid_by'] = 'here';
    }

    return array_merge(['id' => (int) $match['id'], 'by' => $match['by']], $out);
}

/**
 * This site's AUTO_INCREMENT, read straight off the table.
 *
 * `SHOW CREATE TABLE` FIRST, and this is the whole point of the function.
 *
 * `information_schema.TABLES` looks like the obvious source and is a CACHED STATISTIC on
 * MySQL 8, refreshed no more often than `information_schema_stats_expiry`, which defaults to
 * 86400. `SHOW TABLE STATUS` reads the same cache. For up to a day after anything changes
 * they both report a stale number, and MAX(ID)+1 cannot cover for it because deleting a
 * high-numbered post lowers MAX(ID) while leaving the counter where it was.
 *
 * Measured on MySQL 8.4.0 with 6879 as the highest post: information_schema said 6880,
 * SHOW TABLE STATUS said 6880, and the next row inserted got 14102. A dry run built on that
 * promised an id 7000 short of the one the apply created.
 *
 * All three are read and the largest wins, because every one of them can be too LOW and none
 * can be too high: the next insert gets AUTO_INCREMENT or more. SHOW CREATE TABLE prints no
 * AUTO_INCREMENT at all on a table that has never had one, which is what MAX(ID)+1 is for.
 *
 * @return int
 */
function sitepack_site_next_id() {
    global $wpdb;

    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- the table's own counter.
    $create = $wpdb->get_row("SHOW CREATE TABLE {$wpdb->posts}", ARRAY_N);
    $live   = 0;
    if (isset($create[1]) && preg_match('/AUTO_INCREMENT=(\d+)/', (string) $create[1], $m)) {
        $live = (int) $m[1];
    }

    $cached = (int) $wpdb->get_var($wpdb->prepare(
        'SELECT AUTO_INCREMENT FROM information_schema.TABLES'
        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
        $wpdb->posts
    ));
    $max = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
    // phpcs:enable

    return max($live, $cached, $max + 1, 1);
}

/**
 * The state of one id prediction pass: the running counter, and what it has handed out.
 *
 * @param bool $reset Start a fresh pass.
 * @return array Reference to the pass state.
 */
function &sitepack_id_pass($reset = false) {
    static $pass = ['cursor' => 0, 'given' => []];
    if ($reset) { $pass = ['cursor' => 0, 'given' => []]; }
    return $pass;
}

/**
 * Start a fresh id prediction pass. Call this before planning or applying a package.
 *
 * @return void
 */
function sitepack_id_pass_reset() {
    sitepack_id_pass(true);
}

/**
 * Where the counter stands, without spending anything.
 *
 * For reporting what a choice COSTS rather than allocating: the warning about how many ids
 * claiming the sending site's numbering skips needs to know where this site would otherwise
 * have carried on, and asking for that must not itself consume an id.
 *
 * @return int
 */
function sitepack_id_peek() {
    $pass = &sitepack_id_pass();
    if (!$pass['cursor']) { $pass['cursor'] = sitepack_site_next_id(); }
    while (get_post($pass['cursor'])) { $pass['cursor']++; }
    return $pass['cursor'];
}

/**
 * Which id something arriving for the FIRST time will be given, worked out without writing.
 *
 * The dry run and the apply both call this, so the report and the act cannot disagree, which
 * is the same reason sitepack_resolve_item() exists.
 *
 * THE COUNTER IS CARRIED ACROSS THE WHOLE PACKAGE, because MySQL carries its own. Reading
 * AUTO_INCREMENT fresh for every item looked right and was wrong twice over:
 *
 *   - Two new items both got told they would be #4374. Only the first one can be.
 *   - Worse, an image kept at the sending site's id is inserted with an explicit id that is
 *     usually far above this site's counter, and inserting above AUTO_INCREMENT RAISES it.
 *     A package carrying 39 images numbered 6830 upwards, landing on a site whose next id was
 *     4374, promised the page #4374 and created it at #6880. Measured: promised 6880, got
 *     9285, out by 2405. Images are written before content, so this was not a rare race; it
 *     happened on every push where the sending site is numbered higher, which is the normal
 *     case for a staging copy pushing to a live site that was cloned from it long ago.
 *
 * So the cursor only ever goes up, exactly like the counter it is predicting: handing out
 * `next` advances it by one, and handing out a `same` id above it drags it past that id.
 *
 * The number is still a snapshot in the sense every dry run column is: anything OUTSIDE this
 * package that inserts a post in between moves it. What it no longer does is disagree with
 * the package's own effects.
 *
 * @param int  $sender_id The id the item has on the sending site.
 * @param bool $media     Use the image setting rather than the content one.
 * @return array{newid:int,newid_by:string} newid_by is same|next|taken.
 */
function sitepack_plan_new_id($sender_id, $media) {
    $pass = &sitepack_id_pass();
    $key  = ($media ? 'm' : 'c') . '|' . (int) $sender_id;

    /* Idempotent per item, because the dry run and the apply walk the package in different
       orders. The dry run resolves content first and reports images second; the apply primes
       the counter with the images first, because that is the order it WRITES in and the order
       MySQL will see. Asking twice about the same item has to give the same answer, or the
       two halves of the same prediction would drift apart. */
    if (isset($pass['given'][$key])) { return $pass['given'][$key]; }

    if (!$pass['cursor']) { $pass['cursor'] = sitepack_site_next_id(); }

    $want = (string) sitepack_get_option($media ? 'sitepack_new_id_media' : 'sitepack_new_id_content');

    if ('same' === $want && $sender_id > 0 && !get_post($sender_id)) {
        /* MySQL does exactly this to its own counter when a row goes in above it. */
        if ((int) $sender_id >= $pass['cursor']) { $pass['cursor'] = (int) $sender_id + 1; }
        $pass['given'][$key] = ['newid' => (int) $sender_id, 'newid_by' => 'same'];
        return $pass['given'][$key];
    }

    $next = sitepack_id_peek();
    $pass['cursor'] = $next + 1;

    $pass['given'][$key] = [
        'newid'    => $next,
        'newid_by' => ('same' === $want && $sender_id > 0) ? 'taken' : 'next',
    ];
    return $pass['given'][$key];
}

/**
 * How a match was made, and what is about to happen, in words.
 *
 * @param array $r A row from sitepack_resolve_item().
 * @return array{action:string,matched:string,status:string}
 */
function sitepack_resolve_words($r) {
    $object = get_post_status_object($r['status']);
    $name   = $object ? $object->label : $r['status'];

    switch ($r['mode']) {
        case 'skip':
            /* translators: %d: post id on this site. */
            $action = sprintf(__('skip, #%d is already here', 'cargotide-copy-page-to-another-site'), $r['id']);
            break;
        case 'copy':
            /* translators: %d: post id on this site that is being left alone. */
            $action = sprintf(__('add as a new draft, leaving #%d alone', 'cargotide-copy-page-to-another-site'), $r['id']);
            break;
        case 'update':
            /* translators: %d: post id on this site. */
            $action = sprintf(__('update #%d', 'cargotide-copy-page-to-another-site'), $r['id']);
            break;
        default:
            /* translators: %d: post id it will be created with. */
            $action = sprintf(__('create as #%d', 'cargotide-copy-page-to-another-site'), isset($r['newid']) ? $r['newid'] : $r['id']);
    }

    if ('uid' === $r['by']) {
        $matched = __('pushed here before', 'cargotide-copy-page-to-another-site');
    } elseif ('slug' === $r['by']) {
        $matched = __('same type and address', 'cargotide-copy-page-to-another-site');
    } else {
        $matched = __('nothing like it here', 'cargotide-copy-page-to-another-site');
    }

    switch ($r['status_by']) {
        case 'kept':
            /* translators: %s: a post status, such as Published. */
            $status = sprintf(__('%s, unchanged', 'cargotide-copy-page-to-another-site'), $name);
            break;
        case 'forced':
            /* translators: %s: a post status, such as Draft. */
            $status = sprintf(__('%s, set deliberately by the sending site', 'cargotide-copy-page-to-another-site'), $name);
            break;
        case 'sent':
            /* translators: %s: a post status, such as Published. */
            $status = sprintf(__('%s, taken from the sending site', 'cargotide-copy-page-to-another-site'), $name);
            break;
        default:
            $status = $name;
    }

    /* The id this site will actually use, which is the whole point of the two id settings and
       was not reported at all before: the Action column named the SENDER's id on a create,
       even when that id was taken here and the post was going to get a different one. */
    switch (isset($r['newid_by']) ? $r['newid_by'] : '') {
        case 'here':
            /* translators: %d: post id on this site. */
            $idhere = sprintf(__('%d, already here', 'cargotide-copy-page-to-another-site'), $r['newid']);
            break;
        case 'same':
            /* translators: %d: post id, the same on both sites. */
            $idhere = sprintf(__('%d, the sending site\'s id, free here', 'cargotide-copy-page-to-another-site'), $r['newid']);
            break;
        case 'taken':
            /* translators: %d: the id this site will use instead. */
            $idhere = sprintf(__('%d, the sending site\'s id is taken here', 'cargotide-copy-page-to-another-site'), $r['newid']);
            break;
        case 'next':
            /* translators: %d: this site's next id. */
            $idhere = sprintf(__('%d, this site\'s next', 'cargotide-copy-page-to-another-site'), $r['newid']);
            break;
        default:
            $idhere = '';
    }

    $slug = isset($r['slug']) ? '/' . trim((string) $r['slug'], '/') . '/' : '';
    switch (isset($r['slug_by']) ? $r['slug_by'] : '') {
        case 'kept':
            /* translators: %s: a url path, such as /pricing/. */
            $address = sprintf(__('%s, unchanged', 'cargotide-copy-page-to-another-site'), $slug);
            break;
        case 'sent':
            /* translators: %s: a url path, such as /plans/. */
            $address = sprintf(__('%s, taken from the sending site', 'cargotide-copy-page-to-another-site'), $slug);
            break;
        case 'new':
            /* translators: %s: a url path. */
            $address = sprintf(__('%s, new here', 'cargotide-copy-page-to-another-site'), $slug);
            break;
        default:
            $address = $slug;
    }

    $when = '';
    if (!empty($r['date'])) {
        $stamp = strtotime((string) $r['date']);
        $when  = $stamp ? date_i18n(get_option('date_format'), $stamp) : (string) $r['date'];
    }
    switch (isset($r['date_by']) ? $r['date_by'] : '') {
        case 'kept':
            /* translators: %s: a date. */
            $date = sprintf(__('%s, unchanged', 'cargotide-copy-page-to-another-site'), $when);
            break;
        case 'sent':
            /* translators: %s: a date. */
            $date = sprintf(__('%s, taken from the sending site', 'cargotide-copy-page-to-another-site'), $when);
            break;
        case 'now':
            /* translators: %s: a date. */
            $date = sprintf(__('%s, dated on arrival', 'cargotide-copy-page-to-another-site'), $when);
            break;
        default:
            $date = $when;
    }

    return [
        'action'  => $action,
        'matched' => $matched,
        'status'  => $status,
        'id_here' => $idhere,
        'address' => $address,
        'date'    => $date,
    ];
}

/**
 * Apply a package.
 *
 * Order matters: media first so the id map exists before any content is rewritten against it,
 * then the content, then options, then caches.
 *
 * @param string $dir Extracted package folder.
 * @return string[]|WP_Error Log lines.
 */
function sitepack_apply($dir) {
    $plan = sitepack_plan($dir);
    if (is_wp_error($plan)) { return $plan; }

    $manifest = $plan['manifest'];

    /**
     * Fires as an apply begins, before anything has been written.
     *
     * The counterpart to `sitepack_applied`. Between the two, this site is writing content it
     * was given rather than content somebody authored here, and an add-on that reacts to posts
     * being saved needs to know that or it will react to its own import. Without this, two
     * sites syncing to each other would push the same post back and forth forever.
     *
     * @param string $dir      The extracted package folder.
     * @param array  $manifest The package manifest.
     */
    do_action('sitepack_applying', $dir, $manifest);

    $pairs    = sitepack_url_pairs($manifest['source'], home_url());
    $log      = [];
    $map      = [];
    $stamp    = gmdate('Ymd-His');
    $rollback = sitepack_uploads_sub('rollback/' . $stamp);
    $basedir  = trailingslashit(wp_get_upload_dir()['basedir']);

    $media = json_decode((string) @file_get_contents($dir . '/media/media.json'), true);

    /* Decide everything BEFORE anything is written, for two reasons. The files are written
       first and the content second, so by the time an item is reached its own decision has to
       have been made against the site as it was, not as this package has already left it. And
       the media loop below needs to know whether any content is going to be written at all.

       The id pass is primed with the images FIRST, in the same order the dry run walks them
       and the same order they are written in below, because an image that keeps the sending
       site's id drags this site's counter up past it. Deciding content against the counter as
       it stands before that is how the report came to promise an id two and a half thousand
       short of the one the apply produced. */
    sitepack_id_pass_reset();
    sitepack_media_index_reset();
    foreach ((array) $media as $m) {
        if (!sitepack_attachment_here($m, $dir)) {
            sitepack_plan_new_id((int) $m['id'], true);
        }
    }

    $decided = [];
    $writes  = 0;
    foreach (sitepack_read_items($dir) as $item) {
        $decided[$item['uid']] = sitepack_resolve_item($item);
        if ('skip' !== $decided[$item['uid']]['mode']) { $writes++; }
    }
    if (!$writes) {
        /* Nothing is being written, so nothing needs its images. Refreshing the files anyway
           would make "leave what is here alone" false in the one way nobody would check. */
        $media = [];
        if ($decided) {
            $log[] = __('Every item in this package is already here and set to be skipped, so its images were left alone too.', 'cargotide-copy-page-to-another-site');
        }
    }
    foreach ((array) $media as $m) {
        $newid = sitepack_import_attachment($m, $dir, $basedir, $pairs, $log);
        if ($newid && (int) $newid !== (int) $m['id']) { $map[(int) $m['id']] = (int) $newid; }
    }
    if ($map) {
        $log[] = sprintf(
            /* translators: %d: number of attachments renumbered. */
            __('Renumbered %d image(s). The two sites no longer share ids, so check the pages.', 'cargotide-copy-page-to-another-site'),
            count($map)
        );
    }

    $touched = [];
    $uids    = [];   // packaged uid => id on this site, so a child can find its parent
    $pmap    = [];   // id on the SENDING site => id here, for the post-id meta pass below
    foreach (sitepack_read_items($dir) as $item) {
        $row = isset($decided[$item['uid']]) ? $decided[$item['uid']] : null;

        /* A skipped item still answers for its children. The post it matched is sitting right
           there, so a child arriving in the same package attaches to it rather than being
           orphaned because its parent happened to be one this site already had. */
        if ($row && 'skip' === $row['mode']) {
            sitepack_import_item($item, $pairs, $map, $rollback, $log, $manifest['source'], $uids, $row);
            if (isset($item['uid'])) { $uids[$item['uid']] = (int) $row['id']; }
            if (isset($item['id'])) { $pmap[(int) $item['id']] = (int) $row['id']; }
            continue;
        }

        $id = sitepack_import_item($item, $pairs, $map, $rollback, $log, $manifest['source'], $uids, $row);
        if ($id) {
            $touched[] = $id;
            if (isset($item['uid'])) { $uids[$item['uid']] = $id; }
            if (isset($item['id'])) { $pmap[(int) $item['id']] = $id; }
        }
    }

    /* Said again here, not only in the dry run. A package uploaded by hand on the Import tab
       can be applied by somebody who skipped the report, and "the page arrived and renders as
       nothing" is not a thing anyone should have to work out for themselves. */
    $needs = [];
    foreach (sitepack_read_items($dir) as $item) {
        foreach (sitepack_missing_dependencies($item) as $dep) {
            $needs[$dep] = isset($needs[$dep]) ? $needs[$dep] + 1 : 1;
        }
    }
    foreach ($needs as $dep => $count) {
        $log[] = sprintf(
            /* translators: 1: plugin name, 2: how many items needed it. */
            _n(
                '%1$s is not active here, so %2$d item that needs it arrived intact but will not render until you activate it.',
                '%1$s is not active here, so %2$d items that need it arrived intact but will not render until you activate it.',
                $count,
                'cargotide-copy-page-to-another-site'
            ),
            $dep,
            $count
        );
    }

    /* A SECOND pass, after every item has an id here, because item 2 can point at item 5 and
       item 5 did not exist yet when item 2 was written. Attachment ids are handled in the
       first pass instead, which is why media is imported before content: the attachment map
       is complete before any content is rewritten against it, and post ids cannot be. */
    $fixed = sitepack_remap_post_ids($touched, $pmap);
    if ($fixed) {
        $log[] = sprintf(
            /* translators: %d: number of custom fields repointed. */
            __('Repointed %d custom field(s) that referred to content by id.', 'cargotide-copy-page-to-another-site'),
            $fixed
        );
    }

    /* Same pass, different shape. The ids above are stored AS ids; these are spelled into a
       CSS selector inside text the author wrote, so neither the declared key list nor the
       numeric matching above can see them. Before the builder cache is rebuilt, deliberately. */
    $rescoped = sitepack_remap_builder_scopes($touched, $pmap);
    if ($rescoped) {
        $log[] = sprintf(
            /* translators: %d: number of custom fields rescoped. */
            __('Rescoped %d custom field(s) whose CSS named a page by its id on the other site.', 'cargotide-copy-page-to-another-site'),
            $rescoped
        );
    }

    $options = json_decode((string) @file_get_contents($dir . '/options.json'), true);
    foreach ((array) $options as $name => $val) {
        if (!sitepack_option_permitted($name)) {
            /* translators: %s: option name. */
            $log[] = sprintf(__('Option %s refused.', 'cargotide-copy-page-to-another-site'), $name);
            continue;
        }
        $v = sitepack_rewrite(sitepack_decode($val), $pairs);
        file_put_contents(
            $rollback . '/option-' . sanitize_file_name($name) . '.json',
            wp_json_encode(sitepack_encode(get_option($name)))
        );
        update_option($name, $v);
        /* translators: %s: option name. */
        $log[] = sprintf(__('Option %s written.', 'cargotide-copy-page-to-another-site'), $name);
    }

    $cleared = 0;
    foreach ($touched as $id) {
        if (sitepack_clear_builder_cache($id)) { $cleared++; }
    }
    if ($cleared) {
        /* translators: %d: number of pages whose builder cache was rebuilt. */
        $log[] = sprintf(__('Rebuilt the page builder CSS for %d page(s).', 'cargotide-copy-page-to-another-site'), $cleared);
    }
    sitepack_flush_builder_cache();

    file_put_contents(sitepack_uploads_sub('logs') . '/' . $stamp . '.txt', implode("\n", $log));
    /* translators: %s: folder path. */
    $log[] = sprintf(__('Rollback snapshot: %s', 'cargotide-copy-page-to-another-site'), $rollback);

    /**
     * Fires after a package has been applied.
     *
     * @param array    $manifest The package manifest.
     * @param int[]    $touched  Post ids created or updated.
     * @param string[] $log      Log lines.
     */
    do_action('sitepack_applied', $manifest, $touched, $log);

    return $log;
}

/**
 * Write a post's text fields back exactly as packaged.
 *
 * wp_insert_post runs them through kses whenever the acting user lacks `unfiltered_html`, and
 * kses normalises entities, so a bare `&` in a title arrives as `&amp;` and then renders as
 * `&amp;amp;`. Relying on the capability instead would be fragile: multisite administrators do
 * not have it and security plugins routinely remove it.
 *
 * This has to be the LAST thing that touches the row. wp_update_post re-sanitises fields it was
 * not asked to change, so calling it afterwards silently undoes this.
 *
 * @param int   $id     Post id.
 * @param array $fields Packaged post fields.
 */
function sitepack_write_text($id, $fields) {
    global $wpdb;

    $cols = [];
    foreach (['post_title', 'post_content', 'post_excerpt'] as $f) {
        if (array_key_exists($f, $fields)) { $cols[$f] = $fields[$f]; }
    }
    if (!$cols) { return; }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- deliberate: bypasses kses, see above.
    $wpdb->update($wpdb->posts, $cols, ['ID' => $id]);
    clean_post_cache($id);
}

/**
 * Write one packaged custom field exactly as it was packaged.
 *
 * register_meta() sanitize callbacks run on EVERY add_post_meta(), not only on REST writes.
 * Elementor registers one on `_elementor_data` and `_elementor_page_settings` that runs the
 * value through wp_kses_post() whenever the acting user lacks `unfiltered_html`, and a
 * pairing-key push has no WordPress user at all, so on that path the branch always fires.
 *
 * It is destructive in a way nothing reports. A `<script>` inside an HTML widget loses its
 * tags and its body is left on the page as readable text, and in a page's custom CSS every
 * `>` and `<` becomes `&gt;` / `&lt;`, which makes the browser discard the ENTIRE rule, so
 * any layout built on a child combinator collapses on arrival. The sending page is fine, the
 * import reports success, and only the rendered page is wrong.
 *
 * The package is already trusted to exactly this level: sitepack_write_text() writes
 * post_content straight to the row for the same reason, and post_content carries far more
 * than a custom field ever will. The value is restored only for the key being written and
 * the filter comes off again immediately, so no other write on the site is affected.
 *
 * @param int    $id    Post id.
 * @param string $key   Meta key.
 * @param mixed  $value The packaged value, unslashed.
 */
function sitepack_add_meta_raw($id, $key, $value) {
    $restore = static function () use ($value) {
        return $value;
    };

    /* register_meta() with an object_subtype hooks the `_for_{subtype}` variant, and
       sanitize_meta() returns from that one WITHOUT ever reaching the generic hook as soon
       as it has a callback. Which of the two fires therefore depends on how the other plugin
       registered its meta, so both are covered. */
    $hooks = [
        'sanitize_post_meta_' . $key,
        'sanitize_post_meta_' . $key . '_for_' . get_post_type($id),
    ];
    foreach ($hooks as $hook) {
        add_filter($hook, $restore, PHP_INT_MAX);
    }

    add_post_meta($id, $key, wp_slash($value));

    foreach ($hooks as $hook) {
        remove_filter($hook, $restore, PHP_INT_MAX);
    }
}

/**
 * @param array                $m       Packaged attachment.
 * @param string               $dir     Package folder.
 * @param string               $basedir Uploads folder with trailing slash.
 * @param array<string,string> $pairs   URL replacements.
 * @param string[]             $log     Log, by reference.
 * @return int New attachment id, or 0.
 */
/**
 * The library's files indexed by byte size, built once per plan or apply.
 *
 * Content matching has to compare the packaged file against what this site already holds, and
 * doing that per image would stat the whole library once per image. One pass, kept in a static
 * for the length of the run, turns that into a single sweep. Size is the cheap discriminator:
 * two files of different lengths cannot be the same image, so md5 only ever runs on the
 * handful that share a length.
 *
 * @param bool $reset Drop the index, so the next caller rebuilds it.
 * @return array<int,array<int,array{id:int,file:string}>> Size in bytes => rows.
 */
function &sitepack_media_index($reset = false) {
    global $wpdb;
    static $idx = null;

    if ($reset) { $idx = null; return $idx; }
    if (null !== $idx) { return $idx; }

    $idx  = [];
    $base = trailingslashit(wp_get_upload_dir()['basedir']);
    $rows = $wpdb->get_results(
        "SELECT pm.post_id AS id, pm.meta_value AS file
           FROM {$wpdb->postmeta} pm
           INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
          WHERE pm.meta_key = '_wp_attached_file' AND pm.meta_value <> ''"
    );
    foreach ($rows as $r) {
        $path = $base . $r->file;
        if (!is_file($path)) { continue; }
        $idx[(int) filesize($path)][] = ['id' => (int) $r->id, 'file' => (string) $r->file];
    }
    return $idx;
}

function sitepack_media_index_reset() { sitepack_media_index(true); }

/**
 * A filename reduced to what identifies the IMAGE rather than the upload.
 *
 * WordPress appends `-scaled` to anything it shrank on upload, so one site can hold
 * `shot-scaled.png` where another holds `shot.png` for the same picture. The numeric `-1`,
 * `-2` suffixes WordPress adds for a name clash are deliberately NOT stripped: `shot-1.png`
 * and `shot-2.png` are very often two different screenshots.
 *
 * @param string $file Path or filename.
 * @return string Lowercased comparison key.
 */
function sitepack_name_key($file) {
    $name = strtolower(basename((string) $file));
    $ext  = '';
    if (false !== strrpos($name, '.')) {
        $ext  = substr($name, strrpos($name, '.'));
        $name = substr($name, 0, strrpos($name, '.'));
    }
    if ('-scaled' === substr($name, -7)) { $name = substr($name, 0, -7); }
    return $name . $ext;
}

/**
 * EVERY row on this site that already holds the packaged image, lowest id first.
 *
 * One push to staging created 38 extra library rows, and the first fix for it matched on the
 * file's path alone. That was still too narrow: a receiving site can hold the same picture
 * under a different path, or under a different NAME, and a path test calls that a new image
 * and adds yet another row. So the test runs widest-last, and returns all of them rather than
 * the first, because the caller has to collapse however many it finds, not just one.
 *
 *   1. the sending site's id, when that id is an attachment here
 *   2. the same path under uploads
 *   3. the same BYTES anywhere in the library, whatever the file is called
 *   4. the same filename in any folder, ignoring WordPress's `-scaled` suffix, same mime type
 *
 * Step 3 is what makes a second push idempotent after the files have already been refreshed,
 * and step 4 is what catches the picture this site stored under its own name. Step 4 is the
 * only one that can be fooled, by two genuinely different images sharing a name, so it is
 * last, it requires the mime type to agree, and the importer logs it as MATCHED BY NAME.
 *
 * Both sitepack_plan() and sitepack_import_attachment() ask through here, so the dry run and
 * the apply cannot answer differently.
 *
 * @param array  $m   Row from the package's media.json.
 * @param string $dir Package folder, needed for the content test. Omit to skip step 3.
 * @return int[] Attachment ids on this site, ascending. Empty when the image is new here.
 */
function sitepack_attachment_twins($m, $dir = '') {
    global $wpdb;

    $found = [];

    $held = get_post((int) $m['id']);
    if ($held && 'attachment' === $held->post_type) { $found[] = (int) $m['id']; }

    $rel = ltrim((string) (isset($m['file']) ? $m['file'] : ''), '/');
    if ('' === $rel) { return array_values(array_unique($found)); }

    /* 2. the same path */
    foreach ((array) $wpdb->get_col($wpdb->prepare(
        "SELECT p.ID FROM {$wpdb->posts} p"
        . " INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID"
        . " WHERE p.post_type = 'attachment' AND pm.meta_key = '_wp_attached_file'"
        . " AND pm.meta_value = %s", $rel)) as $id) {
        $found[] = (int) $id;
    }

    /* 3. the same bytes */
    $packed = ('' !== $dir) ? $dir . '/media/files/' . $rel : '';
    if ('' !== $packed && is_file($packed)) {
        $idx  = &sitepack_media_index();
        $size = (int) filesize($packed);
        if (!empty($idx[$size])) {
            $hash = md5_file($packed);
            $base = trailingslashit(wp_get_upload_dir()['basedir']);
            foreach ($idx[$size] as $cand) {
                if (md5_file($base . $cand['file']) === $hash) { $found[] = (int) $cand['id']; }
            }
        }
    }

    /* 4. the same name, same mime */
    $key  = sitepack_name_key($rel);
    $mime = (string) (isset($m['mime']) ? $m['mime'] : '');
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.ID AS id, pm.meta_value AS file FROM {$wpdb->posts} p"
        . " INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID"
        . " WHERE p.post_type = 'attachment' AND pm.meta_key = '_wp_attached_file'"
        . " AND pm.meta_value LIKE %s"
        . ('' !== $mime ? ' AND p.post_mime_type = %s' : ''),
        '%' . $wpdb->esc_like(pathinfo($rel, PATHINFO_FILENAME)) . '%',
        $mime
    ));
    foreach ((array) $rows as $r) {
        if (sitepack_name_key($r->file) === $key) { $found[] = (int) $r->id; }
    }

    $found = array_values(array_unique(array_map('intval', $found)));
    sort($found);
    return $found;
}

/**
 * The first of those, or 0. Kept because most callers only need "is it here".
 *
 * @param array  $m   Row from the package's media.json.
 * @param string $dir Package folder.
 * @return int Attachment id on this site, or 0.
 */
function sitepack_attachment_here($m, $dir = '') {
    $twins = sitepack_attachment_twins($m, $dir);
    return $twins ? (int) $twins[0] : 0;
}

/**
 * Is anything on this site still pointing at this attachment?
 *
 * Used before collapsing a duplicate row into the one being kept. A row nothing references is
 * safe to drop; a referenced one is reported and left, because breaking a page to tidy the
 * library is the wrong trade.
 *
 * @param int $id Attachment id.
 * @return string[] Human readable references, empty when there are none.
 */
function sitepack_attachment_refs($id) {
    global $wpdb;
    $refs = [];

    $n = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
        (string) $id));
    if ($n) { $refs[] = $n . ' featured image'; }

    $n = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s", '%wp-image-' . (int) $id . '%'));
    if ($n) { $refs[] = $n . ' in content'; }

    $n = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key <> '_wp_attached_file' AND meta_value LIKE %s",
        '%"id":' . (int) $id . ',%'));
    if ($n) { $refs[] = $n . ' in builder data'; }

    $n = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d", (int) $id));
    if ($n) { $refs[] = $n . ' child'; }

    return $refs;
}

/**
 * Drop the optimizer's WebP/AVIF sidecar for a file that has just been replaced.
 *
 * Images to WebP, EWWW and ShortPixel all keep `<file>.webp` beside the original and serve it
 * AT THE ORIGINAL URL by content negotiation. Refreshing the file in place therefore changes
 * nothing a visitor can see, because every browser sends `Accept: image/webp` and is handed
 * the stale sidecar; only a client that does not ask for WebP, such as curl, sees the new
 * image. Removing the sidecar puts the real file back in front of visitors and lets the
 * optimizer rebuild it on its own schedule, at the RECEIVING site's quality settings.
 *
 * Only the `<file>.<ext>.webp` form is removed. A bare `<file>.webp` beside a png may be a
 * separate attachment in its own right, and deleting a real image would be a far worse fault
 * than leaving one sidecar stale.
 *
 * @param string $dst Absolute path of the file just written.
 * @return int Sidecars removed.
 */
function sitepack_drop_sidecars($dst) {
    $gone = 0;
    foreach (['.webp', '.avif'] as $ext) {
        $side = $dst . $ext;
        if (is_file($side) && @unlink($side)) { $gone++; }
    }
    return $gone;
}

function sitepack_import_attachment($m, $dir, $basedir, $pairs, &$log) {
    global $wpdb;

    /* Files first, and refreshed in place at the same path rather than uploaded again. That
       keeps the URL and the id stable, and it sidesteps any plugin that renames files on
       upload, because nothing is ever uploaded. */
    $wrote = 0;
    $stale = 0;
    foreach ((array) $m['files'] as $rel) {
        $src = $dir . '/media/files/' . $rel;
        $dst = $basedir . $rel;
        if (!is_file($src)) { continue; }
        if (!is_dir(dirname($dst))) { wp_mkdir_p(dirname($dst)); }
        if (!is_file($dst) || md5_file($src) !== md5_file($dst)) {
            copy($src, $dst);
            $stale += sitepack_drop_sidecars($dst);
            $wrote++;
        }
    }

    $id    = (int) $m['id'];
    $twins = sitepack_attachment_twins($m, $dir);
    $here  = $twins ? (int) $twins[0] : 0;
    /* Read BEFORE the row is repointed at the packaged path, so the collapse below can tell
       whether this site was holding the picture somewhere else. */
    $old_rel = $here ? (string) get_post_meta($here, '_wp_attached_file', true) : '';
    $args  = [
        'post_title'     => $m['title'],
        'post_name'      => $m['name'],
        'post_excerpt'   => $m['excerpt'],
        'post_content'   => $m['content'],
        'post_mime_type' => $m['mime'],
        'post_status'    => 'inherit',
        'post_type'      => 'attachment',
        'post_date'      => $m['date'],
    ];

    if ($here) {
        /* Already on this site, either at the sending site's id or at the same path under a
           different one. Updated in place, so the library keeps ONE row per image however far
           the two sites' numbering has drifted apart. */
        $args['ID'] = $here;
        $newid      = wp_update_post(wp_slash($args));
    } else {
        /* Only when this site has been asked to keep the sending site's numbering for images.
           The default IS to keep it, because an image id is embedded in page builder content
           and not renumbering at all is safer than renumbering and rewriting every reference,
           but it is now the receiving site's choice rather than a rule. */
        if ('same' === (string) sitepack_get_option('sitepack_new_id_media') && !get_post($id)) {
            $args['import_id'] = $id;
        }
        $newid = wp_insert_post(wp_slash($args));
    }

    if (!$newid || is_wp_error($newid)) {
        /* translators: %d: attachment id in the package. */
        $log[] = sprintf(__('Image %d could not be created.', 'cargotide-copy-page-to-another-site'), $m['id']);
        return 0;
    }

    sitepack_write_text($newid, [
        'post_title'   => $m['title'],
        'post_content' => sitepack_rewrite($m['content'], $pairs),
        'post_excerpt' => sitepack_rewrite($m['excerpt'], $pairs),
    ]);

    foreach ((array) $m['meta'] as $k => $vals) {
        delete_post_meta($newid, $k);
        foreach ((array) $vals as $v) {
            sitepack_add_meta_raw($newid, $k, sitepack_rewrite(sitepack_decode($v), $pairs));
        }
    }
    update_post_meta($newid, '_wp_attached_file', $m['file']);
    if ('' !== (string) $m['alt']) {
        update_post_meta($newid, '_wp_attachment_image_alt', $m['alt']);
    }
    if (!empty($m['folder'])) {
        sitepack_media_folder_set($newid, $m['folder']);
    }

    /* Collapse every OTHER row this site holds for the same picture. Replacing one copy and
       leaving the rest is what makes a library drift: the page shows the row that was
       refreshed and the library shows all of them. Each extra copy has its own file refreshed
       first, so that any content still pointing at that older url shows the new picture, and
       only then is the row dropped. A row something still references is kept and reported,
       because breaking a page to tidy the library is the wrong trade. */
    $collapsed = $blocked = 0;

    /* The kept row may have been holding the picture under another path, which is what
       WordPress's `-scaled` suffix does: this site uploaded `shot-scaled.png` where the
       package carries `shot.png`. The row is repointed at the packaged path above, so that
       older file would be left on disk holding the OLD picture and any content still linking
       to it would stay stale. Refresh it in place as well. */
    if ($here && '' !== (string) $old_rel && $old_rel !== (string) $m['file']) {
        $src = $dir . '/media/files/' . $m['file'];
        $dst = $basedir . $old_rel;
        if (is_file($src) && is_file($dst) && md5_file($src) !== md5_file($dst)) {
            copy($src, $dst);
            $stale += sitepack_drop_sidecars($dst);
            $wrote++;
        }
    }

    foreach (array_slice($twins, 1) as $twin) {
        $twin = (int) $twin;
        if ($twin === (int) $newid) { continue; }

        $twin_rel = (string) get_post_meta($twin, '_wp_attached_file', true);
        if ('' !== $twin_rel && $twin_rel !== (string) $m['file']) {
            $src = $dir . '/media/files/' . $m['file'];
            $dst = $basedir . $twin_rel;
            if (is_file($src) && is_file($dst) && md5_file($src) !== md5_file($dst)) {
                copy($src, $dst);
                $stale += sitepack_drop_sidecars($dst);
                $wrote++;
            }
        }

        $refs = sitepack_attachment_refs($twin);
        if ($refs) {
            $blocked++;
            $log[] = sprintf(
                /* translators: 1: duplicate attachment id, 2: id being kept, 3: what points at it. */
                __('Image %1$d is another copy of %2$d but is still referenced (%3$s), so its row was kept.', 'cargotide-copy-page-to-another-site'),
                $twin, (int) $newid, implode(', ', $refs));
            continue;
        }

        clean_post_cache($twin);
        $wpdb->delete($wpdb->postmeta, ['post_id' => $twin], ['%d']);
        $wpdb->delete($wpdb->term_relationships, ['object_id' => $twin], ['%d']);
        $wpdb->delete($wpdb->posts, ['ID' => $twin], ['%d']);
        $fb = $wpdb->prefix . 'fbv_attachment_folder';
        if ($fb === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $fb))) {
            $wpdb->delete($fb, ['attachment_id' => $twin], ['%d']);
        }
        $collapsed++;
    }
    if ($collapsed || $blocked) { sitepack_media_index_reset(); }

    $note = '';
    if ($here && (int) $here !== (int) $m['id']) {
        /* Not a renumbering: this site already had the file and keeps its own id for it. */
        $note = '  [' . __('MATCHED BY FILE', 'cargotide-copy-page-to-another-site') . ']';
    } elseif ((int) $newid !== (int) $m['id']) {
        $note = '  [' . __('RENUMBERED', 'cargotide-copy-page-to-another-site') . ']';
    }
    if ($collapsed) {
        /* translators: %d: number of duplicate library rows merged into this one. */
        $note .= '  [' . sprintf(__('%d duplicate row(s) collapsed', 'cargotide-copy-page-to-another-site'), $collapsed) . ']';
    }
    if ($stale) {
        /* translators: %d: number of stale WebP/AVIF sidecars removed. */
        $note .= '  [' . sprintf(__('%d stale WebP/AVIF dropped', 'cargotide-copy-page-to-another-site'), $stale) . ']';
    }

    $log[] = sprintf(
        /* translators: 1: id in the package, 2: id here, 3: number of files written. */
        __('Image %1$d to %2$d, %3$d file(s) written.', 'cargotide-copy-page-to-another-site'),
        $m['id'], $newid, $wrote
    ) . $note;

    return (int) $newid;
}

/**
 * @param array                $item     Packaged item.
 * @param array<string,string> $pairs    URL replacements.
 * @param array<int,int>       $map      Attachment id remap.
 * @param string               $rollback Rollback folder.
 * @param string[]             $log      Log, by reference.
 * @param string               $source   Address of the site the package came from.
 * @param array<string,int>    $uids     Packaged uid => id on this site, for parent lookups.
 * @param array|null           $decided  A row from sitepack_resolve_item(), or null to resolve.
 * @return int Post id, or 0. Zero for a skip as well as for a failure, so a caller that cares
 *             which it was reads $decided['mode'] rather than guessing from the return.
 */
function sitepack_import_item($item, $pairs, $map, $rollback, &$log, $source = '', $uids = [], $decided = null) {
    global $wpdb;

    /* Resolved by the caller when there is one, so that the decision shown in the dry run and
       the decision acted on here are literally the same array and cannot drift apart. */
    if (!is_array($decided)) { $decided = sitepack_resolve_item($item); }

    if ('skip' === $decided['mode']) {
        $log[] = sprintf(
            /* translators: 1: content title, 2: post id on this site. */
            __('"%1$s" is already here as #%2$d and this site is set to skip it.', 'cargotide-copy-page-to-another-site'),
            $item['post']['post_title'], $decided['id']
        );
        return 0;
    }

    /* A copy leaves the matched post alone, so from here on there is nothing to overwrite. */
    $target = 'copy' === $decided['mode'] ? 0 : (int) $decided['id'];

    if ($target) {
        file_put_contents(
            $rollback . '/post-' . $target . '.json',
            wp_json_encode([
                'post' => get_post($target, ARRAY_A),
                'meta' => sitepack_encode(get_post_meta($target)),
            ], JSON_PRETTY_PRINT)
        );
    }

    $fields = sitepack_remap(sitepack_rewrite($item['post'], $pairs), $map);

    /* post_parent is a local post id and the two sites number their content independently, so
       the packaged value is meaningless here. The parent's uid is what travels: look it up
       among the items already applied from this package, then among content this site has
       received before. If neither knows it, detach rather than guess, because a wrong parent
       silently attaches a variation to somebody else's product. */
    if (array_key_exists('parent_uid', $item)) {
        $puid   = (string) $item['parent_uid'];
        $parent = isset($uids[$puid]) ? (int) $uids[$puid] : sitepack_find_by_uid($puid);

        $fields['post_parent'] = $parent;
        if (!$parent) {
            $log[] = sprintf(
                /* translators: %s: content title. */
                __('"%s" belongs to content that is not in this package and is not on this site, so it arrived without its parent.', 'cargotide-copy-page-to-another-site'),
                $item['post']['post_title']
            );
        }
    }

    /* What this site has decided the status should be, which is not always what was sent.
       See sitepack_resolve_item(): by default an update keeps the status the post already
       has here, so a draft on the sending site cannot unpublish a live page on this one. */
    $fields['post_status'] = $decided['status'];

    /* Same idea, for the address and the date. Both travel in the package, so before these
       settings existed an update renamed the live page's url to whatever the sending site
       called it and redated it to whenever the staging copy was written. */
    if (!empty($decided['slug'])) { $fields['post_name'] = $decided['slug']; }
    if (!empty($decided['date'])) {
        $fields['post_date']     = $decided['date'];
        $fields['post_date_gmt'] = get_gmt_from_date($decided['date']);
    }

    /* A staging site is very often kept private with a post password, and that password
       travelled, so an update could lock a live page behind it. There is no setting for this
       because there is no case for sending it: a password belongs to the site the content is
       ON. Content arriving for the FIRST time keeps what it was sent with, since there is
       nothing here to preserve and a brand new private page is not a surprise. */
    if ($target) {
        $here = get_post($target);
        $fields['post_password'] = $here ? $here->post_password : '';
    }

    if ($target) {
        $fields['ID'] = $target;
    } elseif ('copy' !== $decided['mode']
        && 'same' === (string) sitepack_get_option('sitepack_new_id_content')
        && !get_post($item['id'])) {
        /* Deliberately NOT done for a copy. Keeping the sender's id is how two sites that
           hold the same content stay aligned, and a copy is by definition not that content:
           it is a second post that exists so the first one can be left alone. Claiming the
           sender's id for it would make the next push match the copy and never the original.

           The slug IS left as the sender's, which means the draft sits at the same address as
           the page it was told to leave alone. That is deliberate, and it is also simply what
           WordPress does: wp_unique_post_slug() returns early for a draft, so nothing here had
           to decide it. It is the right outcome anyway. The reason to ask for a copy is to
           compare it against what is live and then choose, and one of the two choices is to
           bin the old page and publish this one at the same address. A slug uniquified now
           would have to be unpicked by hand to do that, and WordPress will uniquify it at
           publish time by itself if the old page is still there. */
        $fields['import_id'] = $item['id'];
    }

    $id = $target ? wp_update_post(wp_slash($fields)) : wp_insert_post(wp_slash($fields));
    if (!$id || is_wp_error($id)) {
        /* translators: %s: content title. */
        $log[] = sprintf(__('"%s" could not be saved.', 'cargotide-copy-page-to-another-site'), $item['post']['post_title']);
        return 0;
    }

    /* Drop custom fields the package does not carry, except the ones that belong to this site
       and were deliberately never packaged. */
    $keep = sitepack_meta_denylist();
    foreach (get_post_meta($id) as $k => $unused) {
        if (!isset($item['meta'][$k]) && !in_array($k, $keep, true) && !sitepack_is_backup_meta($k)) {
            delete_post_meta($id, $k);
        }
    }

    foreach ((array) $item['meta'] as $k => $vals) {
        delete_post_meta($id, $k);
        foreach ((array) $vals as $v) {
            $val = sitepack_remap(sitepack_rewrite(sitepack_decode($v), $pairs), $map);
            if (in_array($k, sitepack_id_meta_keys(), true) && isset($map[(int) $val])) {
                $val = $map[(int) $val];
            }

            /**
             * Filter one custom field value as it is written on arrival.
             *
             * The generic remap deliberately will not rewrite every number it sees, because a
             * blanket rule also hits page builder element ids. This is where a field with a
             * shape of its own, such as a list of rows carrying an attachment id, gets its
             * ids renumbered. Passthrough in the free plugin.
             *
             * @param mixed          $val  The value about to be written.
             * @param string         $k    Meta key.
             * @param array<int,int> $map  Old attachment id => new attachment id.
             * @param array          $item The packaged item.
             */
            $val = apply_filters('sitepack_import_meta_value', $val, $k, $map, $item);

            sitepack_add_meta_raw($id, $k, $val);
        }
    }
    update_post_meta($id, '_sitepack_uid', $item['uid']);

    /* When this copy last arrived, and where from.
       This exists so a sending site can tell whether the target was edited AFTER the last
       push, and warn instead of silently overwriting someone's live correction. That check
       belongs to the add-on, but the STAMP has to be written by the free plugin, because the
       receiving site is often the one running free. It costs one meta row, it is GMT so two
       sites in different zones still compare, and it leaks nothing: the address is already
       known to both ends of a connection they set up themselves. */
    update_post_meta($id, '_sitepack_pushed_at', gmdate('Y-m-d H:i:s'));
    update_post_meta($id, '_sitepack_pushed_from', esc_url_raw($source));

    /**
     * Fires before an item's terms are written, while its taxonomies can still be created.
     *
     * A shop's global attributes are rows in the shop's own table rather than ordinary
     * taxonomies, so on a site that has never defined one `taxonomy_exists()` is false and
     * every term using it would be skipped. This is the point where that can still be fixed.
     *
     * @param array $item Packaged item.
     * @param int   $id   Post id on this site.
     */
    do_action('sitepack_before_item_terms', $item, $id);

    foreach ((array) $item['terms'] as $tax => $terms) {
        if (!taxonomy_exists($tax)) {
            /* translators: %s: taxonomy name. */
            $log[] = sprintf(__('Taxonomy %s is not registered here, so its terms were skipped.', 'cargotide-copy-page-to-another-site'), $tax);
            continue;
        }
        $create  = 'create' === (string) sitepack_get_option('sitepack_new_terms');
        $slugs   = [];
        $left    = [];
        foreach ((array) $terms as $t) {
            if (!get_term_by('slug', $t['slug'], $tax)) {
                /* This site has been told not to grow its own taxonomy from arriving content.
                   The usual case is an agency pushing to a client site, where the sending
                   site's working categories have no business appearing on the client's. */
                if (!$create) { $left[] = $t['name']; continue; }

                $parent = 0;
                if ($t['parent']) {
                    $pt     = get_term_by('slug', $t['parent'], $tax);
                    $parent = $pt ? $pt->term_id : 0;
                }
                $r = wp_insert_term($t['name'], $tax, ['slug' => $t['slug'], 'parent' => $parent]);
                if (is_wp_error($r)) { continue; }
            }
            $slugs[] = $t['slug'];
        }
        wp_set_object_terms($id, $slugs, $tax, false);

        if ($left) {
            $log[] = sprintf(
                /* translators: 1: taxonomy name, 2: comma separated term names. */
                __('%1$s not on this site were left off rather than created: %2$s.', 'cargotide-copy-page-to-another-site'),
                $tax,
                implode(', ', $left)
            );
        }
    }

    /* Bump the modified stamp directly rather than through wp_update_post, which would
       re-sanitise the title and undo sitepack_write_text() below. */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see sitepack_write_text().
    $wpdb->update($wpdb->posts, [
        'post_modified'     => current_time('mysql'),
        'post_modified_gmt' => current_time('mysql', 1),
    ], ['ID' => $id]);

    sitepack_write_text($id, $fields);

    if ('copy' === $decided['mode']) {
        $log[] = sprintf(
            /* translators: 1: title, 2: new post id, 3: post id that was left alone. */
            __('"%1$s" added as draft #%2$d. #%3$d was left exactly as it was.', 'cargotide-copy-page-to-another-site'),
            $item['post']['post_title'], $id, $decided['id']
        );
    } else {
        $log[] = sprintf(
            /* translators: 1: title, 2: post id here, 3: number of custom fields. */
            __('"%1$s" saved as #%2$d with %3$d custom field(s).', 'cargotide-copy-page-to-another-site'),
            $item['post']['post_title'], $id, count($item['meta'])
        );
    }

    return (int) $id;
}
