<?php
/**
 * The single source for every option this plugin owns: name, type, default and sanitizer.
 *
 * Everything the plugin can be taught about a particular site lives here rather than in code,
 * because the interesting parts are site-specific: which options a post type needs in order to
 * look right on the far side, which meta must never leave, which post types are worth listing.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Every option, keyed by name.
 *
 * `list` values are stored as arrays of plain identifiers. They are never evaluated, only
 * compared against option and meta keys, so there is no arbitrary-code surface here.
 */
function sitepack_schema() {
    return [
        'sitepack_post_types' => [
            'type'    => 'list',
            'default' => [],   // empty means "every public type with an editor screen"
            'label'   => __('Content types to list', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_options_map' => [
            'type'    => 'map',
            'default' => [],
            'label'   => __('Options each type needs', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_protected_options' => [
            'type'    => 'list',
            'default' => [],
            'label'   => __('Options to never overwrite', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_extra_meta_deny' => [
            'type'    => 'list',
            'default' => [],
            'label'   => __('Extra custom fields to never copy', 'cargotide-copy-page-to-another-site'),
        ],
        /* ---- what this site does with content that arrives ---- */

        /*
         * These two decide what happens to content ALREADY HERE when a package carrying the
         * same content arrives. They belong to the receiving site rather than the sending one
         * because this is the site being written to, and on a real staging-to-live pair the
         * two ends are often not the same person. The sending site cannot talk its way past
         * them; it can only see, in the dry run, what they are going to do.
         */
        'sitepack_on_exists' => [
            'type'    => 'choice',
            'default' => 'update',
            'choices' => ['update', 'copy', 'skip'],
            'label'   => __('When the content is already here', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_update_status' => [
            'type'    => 'choice',
            'default' => 'keep',
            'choices' => ['keep', 'sender'],
            'label'   => __('Status after an update', 'cargotide-copy-page-to-another-site'),
        ],

        /*
         * The address is the same accident as the status, one step further on. post_name
         * travels in the package, so before this option existed an update renamed the live
         * page to whatever the sending site called it. WordPress leaves a redirect behind, so
         * nothing 404s, but the canonical address of a live page changed without anybody
         * asking. `keep` for the same reason `keep` is right for the status: the address a
         * page has been live at was chosen, and a staging copy's is usually an artefact.
         */
        'sitepack_update_slug' => [
            'type'    => 'choice',
            'default' => 'keep',
            'choices' => ['keep', 'sender'],
            'label'   => __('Address after an update', 'cargotide-copy-page-to-another-site'),
        ],

        /*
         * post_date travels too, and it decides where a post sits in the blog, the feeds and
         * the sitemap. A page drafted on staging three months ago would arrive dated three
         * months ago and bury itself. Three choices rather than two because "date it the
         * moment it arrives" is a real editorial want, not a hypothetical one.
         */
        'sitepack_update_date' => [
            'type'    => 'choice',
            'default' => 'keep',
            'choices' => ['keep', 'sender', 'now'],
            'label'   => __('Date after an update', 'cargotide-copy-page-to-another-site'),
        ],

        /*
         * Which id content is given when it arrives here for the FIRST time. Nothing in this
         * plugin matches content by id, so a shared number is a convenience; claiming the
         * sending site's id spends every id below it on this site, permanently.
         *
         * Content and images are separate questions and get separate answers. A page id is
         * used by nothing. An image id is embedded in page builder content, so keeping it
         * skips the renumbering pass, which is the one pass here where a missed reference
         * would not be obvious. Hence `next` for content and `same` for images.
         */
        'sitepack_new_id_content' => [
            'type'    => 'choice',
            'default' => 'next',
            'choices' => ['next', 'same'],
            'label'   => __('Id for content arriving for the first time', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_new_id_media' => [
            'type'    => 'choice',
            'default' => 'same',
            'choices' => ['next', 'same'],
            'label'   => __('Id for images arriving for the first time', 'cargotide-copy-page-to-another-site'),
        ],

        /*
         * A term the arriving content uses that this site has never heard of. Creating it is
         * what has always happened and stays the default, because dropping a category without
         * being asked loses information. An agency pushing to a client site wants the other
         * one: the client's live site should not grow the agency's working categories.
         */
        'sitepack_new_terms' => [
            'type'    => 'choice',
            'default' => 'create',
            'choices' => ['create', 'existing'],
            'label'   => __('Categories and tags that are not here yet', 'cargotide-copy-page-to-another-site'),
        ],

        /* ---- pushing content straight to another site ---- */

        'sitepack_receive_enabled' => [
            'type'    => 'bool',
            'default' => false,   // OFF. Installing the plugin must not open a write endpoint.
            'label'   => __('Let another site push content here', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_receive_from' => [
            'type'    => 'urls',
            'default' => [],      // empty means any authenticated caller
            'label'   => __('Only accept pushes from these sites', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_connections' => [
            'type'    => 'raw',   // managed by remote.php; listed here so uninstall removes it
            'default' => [],
            'label'   => __('Saved connections', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_activity' => [
            'type'    => 'raw',   // managed by activity.php; listed here so uninstall removes it
            'default' => [],
            'label'   => __('Activity log', 'cargotide-copy-page-to-another-site'),
        ],
        'sitepack_receive_key_hash' => [
            'type'    => 'raw',   // a hash, never the key itself
            'default' => '',
            'label'   => __('Pairing key hash', 'cargotide-copy-page-to-another-site'),
        ],

        'sitepack_delete_data_on_uninstall' => [
            'type'    => 'bool',
            'default' => false,
            'label'   => __('Delete this plugin\'s settings when it is deleted', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * What this site may do with content that is already here, in words.
 *
 * Each choice carries a note as well as a label, because the label alone cannot say what the
 * choice costs. "Add it as a new draft" sounds harmless until you have forty of them.
 *
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_on_exists_choices() {
    return [
        'update' => [
            'label' => __('Update it, keeping its address', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The usual choice. The arriving version replaces what is here, at the same web address, with no second copy.', 'cargotide-copy-page-to-another-site'),
        ],
        'copy'   => [
            'label' => __('Add it as a new draft and leave what is here alone', 'cargotide-copy-page-to-another-site'),
            'note'  => __('Nothing already on this site is changed. You get a draft to compare against it, and you decide what to do next. Every push adds another one.', 'cargotide-copy-page-to-another-site'),
        ],
        'skip'   => [
            'label' => __('Skip it', 'cargotide-copy-page-to-another-site'),
            'note'  => __('Anything already here is left untouched, images included. Only content this site has never seen is added.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * What an update does to the status of the content it replaces.
 *
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_update_status_choices() {
    return [
        'keep'   => [
            'label' => __('Keep the status it already has here', 'cargotide-copy-page-to-another-site'),
            'note'  => __('A published page stays published, even if the version being sent is still a draft. Content arriving for the first time is unaffected and keeps the status it was sent with.', 'cargotide-copy-page-to-another-site'),
        ],
        'sender' => [
            'label' => __('Use the status it was sent with', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The sending site decides. A draft there becomes a draft here, which unpublishes the page until you publish it again.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * What an update does to the web address of the content it replaces.
 *
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_update_slug_choices() {
    return [
        'keep'   => [
            'label' => __('Keep the address it has here', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The counterpart of the status rule above. A page that has been live at one address stays at it, whatever the sending site calls it now.', 'cargotide-copy-page-to-another-site'),
        ],
        'sender' => [
            'label' => __('Use the address it was sent with', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The sending site decides. The page here moves to the new address, and WordPress redirects the old one to it.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * Which date content carries once it has been updated.
 *
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_update_date_choices() {
    return [
        'keep'   => [
            'label' => __('Keep the date it has here', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The page keeps the date it was published on, so an edit pushed from another site does not move it in the blog, the feeds or the sitemap.', 'cargotide-copy-page-to-another-site'),
        ],
        'sender' => [
            'label' => __('Use the date it was sent with', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The sending site decides. Useful when the sending site is where the editorial calendar lives.', 'cargotide-copy-page-to-another-site'),
        ],
        'now'    => [
            'label' => __('Set it to the moment it arrives', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The content is dated the push. Useful on a site where an update is meant to read as fresh.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * Which id a piece of content is given when it arrives here for the first time.
 *
 * @param bool $media Wording for images rather than for pages and posts.
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_new_id_choices($media = false) {
    if ($media) {
        return [
            'next' => [
                'label' => __('The next free id on this site', 'cargotide-copy-page-to-another-site'),
                'note'  => __('This site numbers its own images. Everything that refers to an image by id is rewritten on arrival.', 'cargotide-copy-page-to-another-site'),
            ],
            'same' => [
                'label' => __('The same id it has on the sending site', 'cargotide-copy-page-to-another-site'),
                'note'  => __('Nothing has to be rewritten at all. An image id is embedded in page builder content, so this is the safer of the two. If that id is taken here, the next free one is used.', 'cargotide-copy-page-to-another-site'),
            ],
        ];
    }

    return [
        'next' => [
            'label' => __('The next free id on this site', 'cargotide-copy-page-to-another-site'),
            'note'  => __('Content arriving as 412 is created with the id this site would have given it anyway, exactly as if you had added it by hand, and nothing in this site\'s numbering is skipped.', 'cargotide-copy-page-to-another-site'),
        ],
        'same' => [
            'label' => __('The same id it has on the sending site', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The two sites stay numbered identically, and this site never uses the ids in between. If that id is already taken here, the next free one is used instead.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/**
 * What to do with a term the arriving content uses that this site does not have.
 *
 * @return array<string,array{label:string,note:string}>
 */
function sitepack_new_terms_choices() {
    return [
        'create'   => [
            'label' => __('Create them here', 'cargotide-copy-page-to-another-site'),
            'note'  => __('The arriving content keeps every category and tag it had, and a missing branch of a hierarchy is rebuilt in the right shape.', 'cargotide-copy-page-to-another-site'),
        ],
        'existing' => [
            'label' => __('Only use the ones this site already has', 'cargotide-copy-page-to-another-site'),
            'note'  => __('Nothing new is created. The content arrives with the terms this site recognises, and the dry run lists the ones that will be left off.', 'cargotide-copy-page-to-another-site'),
        ],
    ];
}

/** Names of every option this plugin owns. Uninstall loops exactly this and nothing else. */
function sitepack_get_option_names() {
    return array_keys(sitepack_schema());
}

function sitepack_get_option($name) {
    $schema = sitepack_schema();
    if (!isset($schema[$name])) { return null; }
    $value = get_option($name, $schema[$name]['default']);
    $value = sitepack_sanitize_value($value, $schema[$name]['type']);

    /* A stored choice is checked against the list rather than trusted. A value that is no
       longer offered, from an older release or a hand-edited row, falls back to the default
       instead of reaching the importer as something it has no branch for. */
    if ('choice' === $schema[$name]['type']
        && !in_array($value, (array) $schema[$name]['choices'], true)) {
        return $schema[$name]['default'];
    }
    return $value;
}

/**
 * Coerce a stored or submitted value to its schema type.
 *
 * Identifiers are narrowed to the characters WordPress itself allows in an option or meta key,
 * so nothing that arrives from a form, an import or a filter can widen into anything else.
 */
function sitepack_sanitize_value($value, $type) {
    switch ($type) {
        case 'bool':
            return (bool) $value;

        case 'choice':
            /* Narrowed here, checked against the schema's list in sitepack_get_option(). */
            return is_scalar($value) ? sanitize_key((string) $value) : '';

        case 'list':
            $out = [];
            foreach ((array) $value as $v) {
                $v = sitepack_sanitize_key_name($v);
                if ('' !== $v) { $out[] = $v; }
            }
            return array_values(array_unique($out));

        case 'urls':
            /* Site addresses, not identifiers: the `list` sanitizer would strip the colon and
               the slashes and quietly turn every entry into rubbish. */
            $out = [];
            foreach ((array) $value as $v) {
                if (!is_scalar($v)) { continue; }
                $v = untrailingslashit(esc_url_raw(trim((string) $v)));
                if ('' !== $v) { $out[] = $v; }
            }
            return array_values(array_unique($out));

        case 'map':
            $out = [];
            foreach ((array) $value as $k => $names) {
                $k = sitepack_sanitize_key_name($k);
                if ('' === $k) { continue; }
                $clean = sitepack_sanitize_value($names, 'list');
                if ($clean) { $out[$k] = $clean; }
            }
            return $out;
    }
    return $value;
}

/** An option, meta or post-type key: letters, digits, underscore, dash. Nothing else. */
function sitepack_sanitize_key_name($v) {
    if (!is_scalar($v)) { return ''; }
    return substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $v), 0, 191);
}

/** Parse one identifier per line from a textarea into a clean list. */
function sitepack_parse_lines($raw) {
    $out = [];
    foreach (preg_split('/[\r\n,]+/', (string) $raw) as $line) {
        $line = sitepack_sanitize_key_name(trim($line));
        if ('' !== $line) { $out[] = $line; }
    }
    return array_values(array_unique($out));
}

/**
 * Parse "post_type: option_a, option_b" lines into a map.
 *
 * One line per content type. Anything that is not an identifier is dropped rather than escaped,
 * because there is no legitimate reason for it to be here.
 */
function sitepack_parse_map($raw) {
    $out = [];
    foreach (preg_split('/[\r\n]+/', (string) $raw) as $line) {
        if (false === strpos($line, ':')) { continue; }
        list($type, $names) = explode(':', $line, 2);
        $type = sitepack_sanitize_key_name(trim($type));
        if ('' === $type) { continue; }
        $clean = sitepack_parse_lines($names);
        if ($clean) { $out[$type] = $clean; }
    }
    return $out;
}
