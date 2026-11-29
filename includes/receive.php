<?php
/**
 * The receiving half: REST endpoints that let another CargoTide site deliver a package.
 *
 * This is the only code in the plugin that can be reached from outside wp-admin, so it is
 * written to be dull and suspicious. Three rules shape all of it:
 *
 * 1. OFF BY DEFAULT. `sitepack_receive_enabled` starts false. Installing this plugin does not
 *    open a write endpoint on your site; you have to go and turn it on. A released plugin that
 *    quietly starts accepting content would be indefensible.
 *
 * 2. NO SECOND IMPORT PATH. A push assembles a zip, extracts it and then calls the very same
 *    sitepack_plan() and sitepack_apply() the manual upload uses. There is no route by which a
 *    pushed package can behave differently from one a person uploaded by hand, which is the
 *    whole reason to build it this way.
 *
 * 3. NOTHING IS APPLIED BY ARRIVING. Upload and apply are separate calls. A completed upload
 *    has changed nothing on this site until /apply is called and the operator has seen the plan.
 *
 * AUTHENTICATION, two ways in, both revocable from this site:
 *
 *   Application Password  WordPress core since 5.6. The request arrives as a normal logged-in
 *                         user over HTTP Basic, so current_user_can() is real and the site owner
 *                         revokes it from Users > Profile. This is the default and the one to
 *                         prefer.
 *   Pairing key           A 256-bit random string generated here, stored as a SHA-256 hash and
 *                         compared with hash_equals(). It exists because a handful of hosts strip
 *                         the Authorization header before PHP sees it, which breaks Application
 *                         Passwords through no fault of the site owner. It is not a password: it
 *                         is long, random, single purpose, and one click regenerates it.
 *
 * Failed attempts are counted per IP and locked out, so neither credential can be ground down.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/** REST namespace. Versioned separately from the plugin so the contract can outlive a release. */
define('SITEPACK_REST_NS', 'cargotide/v1');

/** How long a half-finished transfer is kept before the cleaner throws it away. */
define('SITEPACK_TRANSFER_TTL', 2 * HOUR_IN_SECONDS);

/** Wrong credentials allowed from one IP before it is locked out, and for how long. */
define('SITEPACK_AUTH_TRIES', 8);
define('SITEPACK_AUTH_LOCKOUT', 15 * MINUTE_IN_SECONDS);

/**
 * How long a freshly generated pairing key stays readable on the Settings tab.
 *
 * It used to be shown for exactly one render, in the response to the request that created it.
 * That is wrong in a way nobody notices until it bites: the next thing you have to do after
 * generating a key is switch "Accept pushes" on and press Save, and that reload threw the key
 * away. The one action the screen was asking for destroyed the only copy of the secret.
 *
 * So it waits here instead, until the person says they have it or this runs out. The cost is
 * stated rather than hidden: for these few minutes the key exists in the options table in
 * plaintext, readable by anyone who can already read this site's database, which is anyone who
 * already owns the site. The hash is still the only thing that authenticates a caller. This is
 * a clipboard, not a credential store.
 */

/* ------------------------------------------------------------------ routes */

add_action('rest_api_init', function () {
    $auth = 'sitepack_receive_permission';

    register_rest_route(SITEPACK_REST_NS, '/site', [
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'sitepack_rest_site',
        'permission_callback' => $auth,
    ]);

    register_rest_route(SITEPACK_REST_NS, '/transfer', [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => 'sitepack_rest_transfer_open',
        'permission_callback' => $auth,
        'args'                => [
            'name'   => ['required' => true,  'type' => 'string'],
            'size'   => ['required' => true,  'type' => 'integer'],
            'sha256' => ['required' => true,  'type' => 'string'],
            'chunks' => ['required' => true,  'type' => 'integer'],
        ],
    ]);

    /* The transfer id is generated here and is 32 hex characters, so the pattern in the route
       is also the only validation the id ever needs: nothing else can reach the filesystem. */
    $id = '(?P<id>[a-f0-9]{32})';

    register_rest_route(SITEPACK_REST_NS, '/transfer/' . $id . '/chunk', [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => 'sitepack_rest_transfer_chunk',
        'permission_callback' => $auth,
    ]);

    register_rest_route(SITEPACK_REST_NS, '/transfer/' . $id . '/plan', [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => 'sitepack_rest_transfer_plan',
        'permission_callback' => $auth,
    ]);

    register_rest_route(SITEPACK_REST_NS, '/transfer/' . $id . '/apply', [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => 'sitepack_rest_transfer_apply',
        'permission_callback' => $auth,
    ]);

    register_rest_route(SITEPACK_REST_NS, '/transfer/' . $id, [
        'methods'             => WP_REST_Server::DELETABLE,
        'callback'            => 'sitepack_rest_transfer_drop',
        'permission_callback' => $auth,
    ]);

    /**
     * Filter the extra routes this site answers on, as route => arguments.
     *
     * An add-on registers a pull or a remote-rollback route through here rather than opening
     * a namespace of its own, so every route on a receiving site goes through the same gate:
     * the permission callback below, which is still the only way in. A route that omits its
     * own permission_callback gets that gate, never a public one.
     *
     * @param array  $routes Route path => register_rest_route() arguments.
     * @param string $id     The transfer-id pattern, for routes that take one.
     */
    foreach ((array) apply_filters('sitepack_remote_routes', [], $id) as $route => $args) {
        if (!is_array($args)) { continue; }
        if (empty($args['permission_callback'])) {
            $args['permission_callback'] = $auth;
        }
        register_rest_route(SITEPACK_REST_NS, $route, $args);
    }
});

/* -------------------------------------------------------------- permission */

/**
 * The one gate in front of every route above.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function sitepack_receive_permission($request) {
    if (!sitepack_get_option('sitepack_receive_enabled')) {
        /* 404 rather than 403: a site that is not accepting pushes should not confirm that the
           feature exists here at all. */
        return new WP_Error('sitepack_closed', __('Not found.', 'cargotide-copy-page-to-another-site'), ['status' => 404]);
    }

    $ip = sitepack_client_ip();
    if (sitepack_auth_locked_out($ip)) {
        return new WP_Error(
            'sitepack_locked',
            __('Too many failed attempts. Try again later.', 'cargotide-copy-page-to-another-site'),
            ['status' => 429]
        );
    }

    /* Path one: a real WordPress user, which is what an Application Password produces. */
    if (is_user_logged_in()) {
        /* Authentication succeeded, so the lockout counter is cleared and not fed: this caller
           proved who they are, they simply are not allowed to do this. */
        sitepack_auth_ok($ip);
        if (!current_user_can(sitepack_receive_capability())) {
            return new WP_Error(
                'sitepack_forbidden',
                __('That account is not allowed to push content to this site.', 'cargotide-copy-page-to-another-site'),
                ['status' => 403]
            );
        }
        return sitepack_receive_check_source($request, $ip);
    }

    /* Path two: the pairing key, for hosts that eat the Authorization header. */
    $offered = (string) $request->get_header('x-cargotide-key');
    $stored  = (string) get_option('sitepack_receive_key_hash', '');

    if ('' !== $offered && '' !== $stored && hash_equals($stored, hash('sha256', $offered))) {
        sitepack_auth_ok($ip);
        return sitepack_receive_check_source($request, $ip);
    }

    sitepack_auth_failed($ip);
    return new WP_Error(
        'sitepack_unauthorized',
        __('Sign in with an application password, or send a valid pairing key.', 'cargotide-copy-page-to-another-site'),
        ['status' => 401]
    );
}

/**
 * Which capability a pushing account must hold.
 *
 * `import` rather than `manage_options`, because that is the capability WordPress itself uses
 * for bringing content in from elsewhere, and it lets a site owner hand the job to an editor
 * without also handing over the whole settings screen.
 *
 * @return string
 */
function sitepack_receive_capability() {
    /**
     * Filter the capability required to push content to this site.
     *
     * @param string $cap Capability name.
     */
    return (string) apply_filters('sitepack_receive_capability', 'import');
}

/**
 * Optional allowlist: only accept pushes from named sites.
 *
 * Empty means any authenticated caller, which is already a high bar. When it is set, the caller
 * must name itself and be on the list. This is defence in depth rather than authentication:
 * the header is self-reported, so it stops a misdirected push, not an attacker.
 *
 * @param WP_REST_Request $request Request.
 * @param string          $ip      Caller IP.
 * @return true|WP_Error
 */
function sitepack_receive_check_source($request, $ip) {
    $allowed = (array) sitepack_get_option('sitepack_receive_from');
    if (!$allowed) { return true; }

    $claimed = untrailingslashit((string) $request->get_header('x-cargotide-source'));
    foreach ($allowed as $one) {
        if (untrailingslashit($one) === $claimed && '' !== $claimed) { return true; }
    }

    /* Not counted: the caller authenticated. This is a configuration mismatch, and treating it
       as an attack locks the site owner out of their own push. */
    return new WP_Error(
        'sitepack_source',
        __('This site does not accept pushes from that address.', 'cargotide-copy-page-to-another-site'),
        ['status' => 403]
    );
}

/* ------------------------------------------------------------- rate limiting */

function sitepack_client_ip() {
    /* REMOTE_ADDR only. The X-Forwarded-For family is caller-supplied and would let anyone reset
       their own lockout by inventing a new one. Behind a reverse proxy this collapses everyone
       to one bucket, which fails safe rather than open. */
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '0';
    return md5($ip);
}

function sitepack_auth_key($ip) {
    return 'sitepack_auth_' . $ip;
}

function sitepack_auth_locked_out($ip) {
    return (int) get_transient(sitepack_auth_key($ip)) >= SITEPACK_AUTH_TRIES;
}

function sitepack_auth_failed($ip) {
    $key = sitepack_auth_key($ip);
    $n   = (int) get_transient($key);
    set_transient($key, $n + 1, SITEPACK_AUTH_LOCKOUT);
}

/** Forget the failures from this address. Called the moment a credential checks out. */
function sitepack_auth_ok($ip) {
    delete_transient(sitepack_auth_key($ip));
}

/* ------------------------------------------------------------------ routes */

/**
 * Handshake. Tells the pushing site what it is talking to before it sends 25MB at it.
 *
 * @return WP_REST_Response
 */
function sitepack_rest_site() {
    return rest_ensure_response([
        'plugin'     => 'cargotide',
        'version'    => SITEPACK_VERSION,
        'format'     => SITEPACK_FORMAT,
        'name'       => get_bloginfo('name'),
        'home'       => home_url(),
        'wp'         => get_bloginfo('version'),
        'chunk_size' => sitepack_max_chunk(),
        'user'       => is_user_logged_in() ? wp_get_current_user()->user_login : null,
        'auth'       => is_user_logged_in() ? 'application-password' : 'pairing-key',
        /* What this end can do. A pushing site reads this to say which END is missing a
           feature, rather than letting the operator hit an unexplained 404 on a route. */
        'directions' => sitepack_push_directions(),
    ]);
}

/**
 * Largest chunk this site can actually swallow.
 *
 * Advertised rather than assumed, because the limit belongs to the receiving host and the
 * pushing site has no way to guess it. 20% is left as headroom for the multipart envelope.
 *
 * @return int Bytes.
 */
function sitepack_max_chunk() {
    $limits = [2 * MB_IN_BYTES];
    foreach (['upload_max_filesize', 'post_max_size'] as $key) {
        $v = wp_convert_hr_to_bytes((string) ini_get($key));
        if ($v > 0) { $limits[] = (int) ($v * 0.8); }
    }
    return max(256 * KB_IN_BYTES, min($limits));
}

/**
 * Open a transfer. Nothing is written to the site yet, only to a scratch folder.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function sitepack_rest_transfer_open($request) {
    $size   = (int) $request->get_param('size');
    $chunks = (int) $request->get_param('chunks');
    $sha    = strtolower((string) $request->get_param('sha256'));

    if ($size <= 0 || $chunks <= 0 || $chunks > 4000) {
        return new WP_Error('sitepack_bad_transfer', __('Bad transfer description.', 'cargotide-copy-page-to-another-site'), ['status' => 400]);
    }
    if (!preg_match('/^[a-f0-9]{64}$/', $sha)) {
        return new WP_Error('sitepack_bad_transfer', __('Bad checksum.', 'cargotide-copy-page-to-another-site'), ['status' => 400]);
    }
    $max = sitepack_max_package();
    if ($size > $max) {
        return new WP_Error(
            'sitepack_too_big',
            sprintf(
                /* translators: 1: package size, 2: allowed size. */
                __('That package is %1$s. This site accepts up to %2$s.', 'cargotide-copy-page-to-another-site'),
                size_format($size),
                size_format($max)
            ),
            ['status' => 413]
        );
    }

    $id  = bin2hex(random_bytes(16));
    $dir = sitepack_uploads_sub('incoming/push-' . $id);

    $transfer = [
        'id'       => $id,
        'name'     => sanitize_file_name((string) $request->get_param('name')),
        'size'     => $size,
        'sha256'   => $sha,
        'chunks'   => $chunks,
        'have'     => [],
        'source'   => untrailingslashit((string) $request->get_header('x-cargotide-source')),
        'opened'   => time(),
        'applied'  => false,
    ];
    set_transient('sitepack_tx_' . $id, $transfer, SITEPACK_TRANSFER_TTL);
    sitepack_gc_transfers();

    return rest_ensure_response([
        'transfer'   => $id,
        'chunk_size' => sitepack_max_chunk(),
        'expires_in' => SITEPACK_TRANSFER_TTL,
        'dir'        => basename($dir),
    ]);
}

/**
 * Largest package this site will accept at all.
 *
 * @return int Bytes.
 */
function sitepack_max_package() {
    /**
     * Filter the largest package this site will accept over a push.
     *
     * @param int $bytes Default 256MB.
     */
    return (int) apply_filters('sitepack_max_package', 256 * MB_IN_BYTES);
}

/**
 * Take one chunk. The body is the raw bytes; the index rides in a header.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function sitepack_rest_transfer_chunk($request) {
    $tx = sitepack_transfer_get($request['id']);
    if (is_wp_error($tx)) { return $tx; }

    $index = (int) $request->get_header('x-cargotide-chunk');
    if ($index < 0 || $index >= $tx['chunks']) {
        return new WP_Error('sitepack_bad_chunk', __('Chunk out of range.', 'cargotide-copy-page-to-another-site'), ['status' => 400]);
    }

    $body = $request->get_body();
    if ('' === $body) {
        return new WP_Error('sitepack_bad_chunk', __('Empty chunk.', 'cargotide-copy-page-to-another-site'), ['status' => 400]);
    }
    if (strlen($body) > sitepack_max_chunk() * 2) {
        return new WP_Error('sitepack_bad_chunk', __('Chunk too large.', 'cargotide-copy-page-to-another-site'), ['status' => 413]);
    }

    $dir = sitepack_uploads_sub('incoming/push-' . $tx['id']);
    /* Named by integer index, so no caller-supplied string ever reaches a path. */
    $written = file_put_contents($dir . '/part-' . $index, $body);
    if (false === $written) {
        return new WP_Error('sitepack_write', __('Could not write that chunk to disk.', 'cargotide-copy-page-to-another-site'), ['status' => 500]);
    }

    $tx['have'][$index] = $written;
    set_transient('sitepack_tx_' . $tx['id'], $tx, SITEPACK_TRANSFER_TTL);

    return rest_ensure_response([
        'received' => count($tx['have']),
        'of'       => $tx['chunks'],
        'bytes'    => array_sum($tx['have']),
    ]);
}

/**
 * Assemble, verify, extract, and report what applying it would do. Changes nothing.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function sitepack_rest_transfer_plan($request) {
    $tx = sitepack_transfer_get($request['id']);
    if (is_wp_error($tx)) { return $tx; }

    $dir = sitepack_uploads_sub('incoming/push-' . $tx['id']);
    $zip = $dir . '/package.zip';

    if (count($tx['have']) !== $tx['chunks']) {
        return new WP_Error(
            'sitepack_incomplete',
            sprintf(
                /* translators: 1: chunks received, 2: chunks expected. */
                __('Only %1$d of %2$d chunks arrived.', 'cargotide-copy-page-to-another-site'),
                count($tx['have']),
                $tx['chunks']
            ),
            ['status' => 409]
        );
    }

    if (!is_file($zip)) {
        /* Appended a part at a time rather than streamed through an open handle. A handle
           is a direct filesystem call, which rules out the hosts that reach their files over
           FTP; appending holds no more in memory than the single part being written, which
           is the same guarantee the handle gave. A failed write deletes the half-built zip,
           because a truncated archive that survived would fail its checksum on every retry
           and nothing would say why. */
        if (false === file_put_contents($zip, '')) {
            return new WP_Error('sitepack_write', __('Could not assemble the package.', 'cargotide-copy-page-to-another-site'), ['status' => 500]);
        }
        for ($i = 0; $i < $tx['chunks']; $i++) {
            $part = $dir . '/part-' . $i;
            if (!is_file($part)) {
                wp_delete_file($zip);
                return new WP_Error('sitepack_incomplete', __('A chunk went missing during assembly.', 'cargotide-copy-page-to-another-site'), ['status' => 409]);
            }
            if (false === file_put_contents($zip, (string) file_get_contents($part), FILE_APPEND)) {
                wp_delete_file($zip);
                return new WP_Error('sitepack_write', __('Could not assemble the package.', 'cargotide-copy-page-to-another-site'), ['status' => 500]);
            }
            wp_delete_file($part);
        }
    }

    /* The checksum is the whole reason chunking is safe: a truncated or reordered upload cannot
       be extracted, because it will not match what the sending site hashed before it started. */
    $actual = hash_file('sha256', $zip);
    if (!hash_equals($tx['sha256'], (string) $actual)) {
        sitepack_rmdir($dir);
        delete_transient('sitepack_tx_' . $tx['id']);
        return new WP_Error(
            'sitepack_checksum',
            __('The package did not survive the trip: its checksum does not match. Nothing was imported. Push it again.', 'cargotide-copy-page-to-another-site'),
            ['status' => 422]
        );
    }

    $extract = $dir . '/package';
    if (!is_dir($extract)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        $un = unzip_file($zip, $extract);
        if (is_wp_error($un)) {
            sitepack_rmdir($dir);
            return new WP_Error('sitepack_unzip', $un->get_error_message(), ['status' => 422]);
        }
    }
    if (!is_file($extract . '/manifest.json')) {
        sitepack_rmdir($dir);
        return new WP_Error('sitepack_manifest', __('That zip is not a CargoTide package: it has no manifest.', 'cargotide-copy-page-to-another-site'), ['status' => 422]);
    }

    $plan = sitepack_plan($extract);
    if (is_wp_error($plan)) {
        $plan->add_data(['status' => 422]);
        return $plan;
    }

    return rest_ensure_response([
        'transfer' => $tx['id'],
        'plan'     => $plan,
        'target'   => ['name' => get_bloginfo('name'), 'home' => home_url()],
    ]);
}

/**
 * Apply a transfer that has already been planned. This is the only call that writes.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function sitepack_rest_transfer_apply($request) {
    $tx = sitepack_transfer_get($request['id']);
    if (is_wp_error($tx)) { return $tx; }

    if (!empty($tx['applied'])) {
        return new WP_Error('sitepack_done', __('That transfer has already been applied.', 'cargotide-copy-page-to-another-site'), ['status' => 409]);
    }

    $dir     = sitepack_uploads_sub('incoming/push-' . $tx['id']);
    $extract = $dir . '/package';
    if (!is_file($extract . '/manifest.json')) {
        return new WP_Error(
            'sitepack_unplanned',
            __('Ask for the dry run before applying. Nothing has been extracted yet.', 'cargotide-copy-page-to-another-site'),
            ['status' => 409]
        );
    }

    $result = sitepack_apply($extract);
    if (is_wp_error($result)) {
        $result->add_data(['status' => 500]);
        return $result;
    }

    $tx['applied'] = time();
    set_transient('sitepack_tx_' . $tx['id'], $tx, SITEPACK_TRANSFER_TTL);

    /* The extracted copy is scaffolding; the rollback folder sitepack_apply() wrote is what
       matters now, and that lives outside this transfer. */
    sitepack_rmdir($dir);

    return rest_ensure_response([
        'transfer' => $tx['id'],
        'applied'  => true,
        'result'   => $result,
    ]);
}

/**
 * Abandon a transfer and delete its scratch folder.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function sitepack_rest_transfer_drop($request) {
    $tx = sitepack_transfer_get($request['id']);
    if (is_wp_error($tx)) { return $tx; }

    sitepack_rmdir(sitepack_uploads_sub('incoming/push-' . $tx['id']));
    delete_transient('sitepack_tx_' . $tx['id']);

    return rest_ensure_response(['dropped' => true]);
}

/* ----------------------------------------------------------------- helpers */

/**
 * Load a transfer by id, or explain why not.
 *
 * @param string $id Transfer id.
 * @return array|WP_Error
 */
function sitepack_transfer_get($id) {
    $id = (string) $id;
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        return new WP_Error('sitepack_no_transfer', __('No such transfer.', 'cargotide-copy-page-to-another-site'), ['status' => 404]);
    }
    $tx = get_transient('sitepack_tx_' . $id);
    if (!is_array($tx)) {
        return new WP_Error(
            'sitepack_no_transfer',
            __('That transfer has expired or was never opened. Start the push again.', 'cargotide-copy-page-to-another-site'),
            ['status' => 404]
        );
    }
    return $tx;
}

/**
 * Throw away scratch folders from transfers that were never finished.
 *
 * Transients expire on their own; the folders on disk do not, and a push that was interrupted
 * halfway leaves real megabytes behind. Runs on every transfer open, which is often enough for
 * a tool used a handful of times a day and costs one directory listing.
 */
function sitepack_gc_transfers() {
    $base = sitepack_uploads_sub('incoming');
    foreach ((array) glob($base . '/push-*', GLOB_ONLYDIR) as $dir) {
        $id = substr(basename($dir), 5);
        if (get_transient('sitepack_tx_' . $id)) { continue; }
        if (filemtime($dir) > time() - SITEPACK_TRANSFER_TTL) { continue; }
        sitepack_rmdir($dir);
    }
}

/**
 * Create, or rotate, this site's pairing key.
 *
 * Only the hash is stored, which is the same bargain WordPress makes with an application
 * password, and the plaintext is kept NOWHERE. It is returned to the caller, printed once in
 * the response to the request that made it, and then it is gone.
 *
 * It used to be held in a transient for fifteen minutes so that a later save of the same
 * screen could not destroy it. wordpress.org flagged that on review and they were right: a
 * transient lives in `wp_options`, where every other plugin on the site, every database dump
 * and anyone with read access can see it, which hands straight back the only thing storing a
 * hash was for. The reason it seemed necessary was wrong anyway. The Generate button sits
 * inside the settings form and submits it, so the settings are already saved by the time the
 * key is shown and there is no second save to lose it to.
 *
 * @return string The new key, in plaintext. Show it now or lose it.
 */
function sitepack_receive_new_key() {
    $key = bin2hex(random_bytes(32));
    update_option('sitepack_receive_key_hash', hash('sha256', $key), false);
    return $key;
}

/** Forget the pairing key entirely. Any site holding it is locked out at once. */
function sitepack_receive_revoke_key() {
    delete_option('sitepack_receive_key_hash');
    sitepack_forget_key();
}

/**
 * Drop any plaintext key an older version of this plugin left in a transient.
 *
 * A pre-release build held a freshly generated key for fifteen minutes so that a later save
 * could not destroy it. Nothing writes one any more and no released version ever did, but a
 * development install carrying the old row should not keep it, so it is removed at the two
 * moments that mean the key is finished with: revoking it, and uninstalling.
 *
 * @return void
 */
function sitepack_forget_key() {
    delete_transient('sitepack_key_reveal_' . get_current_user_id());
}
