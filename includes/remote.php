<?php
/**
 * The sending half: saved connections, and the client that pushes a package to one.
 *
 * HOW THE SECRET IS KEPT
 *
 * There is no key store in WordPress, so a plugin holding a remote credential has three honest
 * options and one dishonest one. The dishonest one is to encrypt with a key shipped inside the
 * plugin and call the result secure. This file does not do that.
 *
 *   Best     Put the secret in wp-config.php and store only its constant name here. Nothing
 *            sensitive touches the database at all. Set the credential field to
 *            `constant:MY_CONSTANT_NAME` to use it.
 *   Default  Encrypt with libsodium, keyed off this site's own AUTH_KEY and SECURE_AUTH_SALT.
 *            A stolen database dump is useless without wp-config.php.
 *
 * Be clear about the limit, because overstating it is worse than not encrypting: anyone who can
 * read wp-config.php can read the secret, and anyone who can read wp-config.php can already do
 * anything they like to this site anyway. What this protects against is the realistic case, a
 * leaked database, and it is stated that way in the UI rather than sold as more.
 *
 * The option is not autoloaded, is never printed back into a form field, and never appears in a
 * log line, an error message or a WP_Error.
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/** How long to wait on the far site. Applying a package is slow; assembling one is not. */
define('SITEPACK_HTTP_TIMEOUT', 30);
define('SITEPACK_APPLY_TIMEOUT', 300);

/* ------------------------------------------------------------------ crypto */

/**
 * The encryption key for secrets at rest, derived from this install's own salts.
 *
 * Changing the salts in wp-config.php makes every saved secret unreadable, which is correct:
 * rotating salts is meant to invalidate everything derived from them, and re-entering an
 * application password is a ten second job.
 *
 * @return string|null 32 raw bytes, or null if this site cannot do it.
 */
function sitepack_secret_key() {
    if (!function_exists('sodium_crypto_generichash') || !defined('AUTH_KEY') || !defined('SECURE_AUTH_SALT')) {
        return null;
    }
    return sodium_crypto_generichash('cargotide-connection-v1|' . AUTH_KEY . '|' . SECURE_AUTH_SALT, '', 32);
}

/**
 * Encrypt a secret for storage.
 *
 * @param string $plain Secret.
 * @return string Storable string, or the plaintext prefixed as such if this site has no sodium.
 */
function sitepack_secret_encrypt($plain) {
    $key = sitepack_secret_key();
    if (null === $key) {
        /* Marked, not silently degraded, so the UI can say so out loud rather than implying a
           protection that is not there. */
        return 'plain:' . $plain;
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}

/**
 * Read a stored secret back.
 *
 * @param string $stored Stored value.
 * @return string Plaintext, or '' if it cannot be read.
 */
function sitepack_secret_decrypt($stored) {
    $stored = (string) $stored;

    if (0 === strpos($stored, 'constant:')) {
        $name = substr($stored, 9);
        return defined($name) ? (string) constant($name) : '';
    }
    if (0 === strpos($stored, 'plain:')) {
        return substr($stored, 6);
    }
    if (0 !== strpos($stored, 'v1:')) {
        return '';
    }

    $key = sitepack_secret_key();
    if (null === $key) { return ''; }

    $raw = base64_decode(substr($stored, 3), true);
    if (false === $raw || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) { return ''; }

    $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain  = sodium_crypto_secretbox_open($cipher, $nonce, $key);

    return false === $plain ? '' : $plain;
}

/**
 * How a stored secret should be described to a person, without revealing it.
 *
 * @param string $stored Stored value.
 * @return string
 */
function sitepack_secret_describe($stored) {
    if (0 === strpos((string) $stored, 'constant:')) {
        /* translators: %s: PHP constant name. */
        return sprintf(__('read from the %s constant in wp-config.php', 'cargotide-copy-page-to-another-site'), substr($stored, 9));
    }
    if (0 === strpos((string) $stored, 'plain:')) {
        return __('stored unencrypted, this site has no libsodium', 'cargotide-copy-page-to-another-site');
    }
    if ('' === sitepack_secret_decrypt($stored)) {
        return __('unreadable, re-enter it', 'cargotide-copy-page-to-another-site');
    }
    return __('encrypted with this site\'s salts', 'cargotide-copy-page-to-another-site');
}

/* ------------------------------------------------------------- connections */

/**
 * Every saved connection, keyed by id.
 *
 * @return array<string,array>
 */
function sitepack_connections_raw() {
    $all = get_option('sitepack_connections', []);
    return is_array($all) ? $all : [];
}

/**
 * The saved sites this user may actually use.
 *
 * Separate from sitepack_connections_raw() on purpose, and the distinction is load bearing.
 * Anything that WRITES the list back must read the raw one: an add-on that scopes this list per
 * user would otherwise cause a save to silently delete every site the current user cannot see.
 * Everything that only reads, including sitepack_connection(), goes through here, so one filter
 * covers both the list and a lookup by id and there is no way to reach a hidden site by
 * guessing its id.
 *
 * @return array<string,array>
 */
function sitepack_connections() {
    /**
     * Filter the saved sites available to the current user.
     *
     * Passthrough in the free plugin. An add-on uses this to give one person staging and
     * another person live. Never use it from code that saves the list back.
     *
     * @param array<string,array> $all Connection id => connection.
     */
    return (array) apply_filters('sitepack_connections', sitepack_connections_raw());
}

/**
 * How many sites may be saved here.
 * Which directions content can move in.
 *
 * The free plugin pushes. An add-on adds `pull`, and both ends have to have it, so the screen
 * can say which end is missing instead of failing with a REST error.
 *
 * @return string[]
 */
function sitepack_push_directions() {
    $dirs = (array) apply_filters('sitepack_push_directions', ['push']);
    return array_values(array_unique(array_merge(['push'], $dirs)));
}

/**
 * One connection by id.
 *
 * @param string $id Connection id.
 * @return array|null
 */
function sitepack_connection($id) {
    $all = sitepack_connections();
    return isset($all[$id]) ? $all[$id] : null;
}

/**
 * Create or update a connection.
 *
 * An empty secret on an update means "leave the saved one alone", so re-saving a connection to
 * change its label does not require typing the credential again, and the form never has to hold
 * the real value in order to submit it.
 *
 * @param array $in Raw field values.
 * @return array|WP_Error The saved connection.
 */
function sitepack_connection_save($in) {
    $id  = isset($in['id']) ? sanitize_key($in['id']) : '';
    $all = sitepack_connections_raw();   // writes back: must never see a scoped list
    $was = ($id && isset($all[$id])) ? $all[$id] : [];

    $url = esc_url_raw(trim((string) (isset($in['url']) ? $in['url'] : '')));
    $url = untrailingslashit($url);
    if (!$url || !sitepack_validate_url($url)) {
        return new WP_Error('sitepack_conn', __('That does not look like a site address.', 'cargotide-copy-page-to-another-site'));
    }
    if ('https' !== wp_parse_url($url, PHP_URL_SCHEME) && !sitepack_allow_insecure($url)) {
        return new WP_Error(
            'sitepack_conn',
            __('Use https. An application password sent over plain http is readable by anything between the two sites.', 'cargotide-copy-page-to-another-site')
        );
    }

    $auth = ('key' === (isset($in['auth']) ? $in['auth'] : 'app')) ? 'key' : 'app';
    $user = sanitize_user((string) (isset($in['user']) ? $in['user'] : ''), true);
    if ('app' === $auth && '' === $user) {
        return new WP_Error('sitepack_conn', __('An application password needs the username it belongs to.', 'cargotide-copy-page-to-another-site'));
    }

    /* Application passwords are shown with spaces for readability and are not meant to keep
       them. Core strips them on check, so strip them on save too, or a pasted password fails
       for a reason nobody can see. */
    $secret = trim((string) (isset($in['secret']) ? $in['secret'] : ''));
    if ('app' === $auth) {
        $secret = str_replace(["\xC2\xA0", ' '], '', $secret);
    }

    if ('' === $secret) {
        if (empty($was['secret'])) {
            return new WP_Error('sitepack_conn', __('Enter the application password or pairing key.', 'cargotide-copy-page-to-another-site'));
        }
        $stored = $was['secret'];
    } elseif (0 === strpos($secret, 'constant:')) {
        $name = substr($secret, 9);
        if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', $name)) {
            return new WP_Error('sitepack_conn', __('That is not a valid PHP constant name.', 'cargotide-copy-page-to-another-site'));
        }
        if (!defined($name)) {
            /* translators: %s: constant name. */
            return new WP_Error('sitepack_conn', sprintf(__('%s is not defined in wp-config.php on this site.', 'cargotide-copy-page-to-another-site'), $name));
        }
        $stored = 'constant:' . $name;
    } else {
        $stored = sitepack_secret_encrypt($secret);
    }

    if (!$id) { $id = substr(md5($url . microtime()), 0, 12); }

    $all[$id] = [
        'id'      => $id,
        'label'   => sanitize_text_field((string) (isset($in['label']) ? $in['label'] : '')) ?: wp_parse_url($url, PHP_URL_HOST),
        'url'     => $url,
        'auth'    => $auth,
        'user'    => $user,
        'secret'  => $stored,
        'saved'   => time(),
    ];
    update_option('sitepack_connections', $all, false);

    if (function_exists('sitepack_log_event')) {
        sitepack_log_event(
            'site',
            $was ? __('Updated a saved site.', 'cargotide-copy-page-to-another-site') : __('Saved a new site.', 'cargotide-copy-page-to-another-site'),
            '' !== (string) $all[$id]['label'] ? $all[$id]['label'] : $all[$id]['url']
        );
    }

    return $all[$id];
}

/**
 * Delete a connection.
 *
 * @param string $id Connection id.
 */
function sitepack_connection_delete($id) {
    $all  = sitepack_connections_raw();   // writes back: must never see a scoped list
    $id   = sanitize_key($id);
    $gone = isset($all[$id]) ? $all[$id] : null;
    unset($all[$id]);

    if ($gone && function_exists('sitepack_log_event')) {
        sitepack_log_event(
            'site',
            __('Removed a saved site.', 'cargotide-copy-page-to-another-site'),
            '' !== (string) $gone['label'] ? $gone['label'] : $gone['url']
        );
    }
    update_option('sitepack_connections', $all, false);
}

/**
 * Whether this address is a development site on this machine or this network.
 *
 * One definition, used by three rules that would otherwise drift apart: whether plain http is
 * tolerable, whether a private address may be reached at all, and whether a self-signed
 * certificate is expected. A site you are developing against answers to a name that cannot
 * leave the machine; a site your customers use does not.
 *
 * @param string $url Target.
 * @return bool
 */
function sitepack_is_dev_host($url) {
    $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    if ('' === $host) { return false; }

    /* A development hostname by name. Local by Flywheel uses .local, Valet and DDEV use .test,
       and `localhost` needs no explanation. */
    $dev = ('localhost' === $host) || (bool) preg_match('/\.(local|test|localhost)$/', $host);

    /* Or a literal address that nothing outside this machine or network can route to.
       With these flags FILTER_VALIDATE_IP returns FALSE for a private or reserved address,
       so here a false is what identifies a development host rather than a bad one. The
       is-it-an-IP-at-all test has to come first: without it every ordinary domain name
       also returns false and the check passes everything, which is the bug this replaces.
       It shipped in no release. It would have let an application password be sent to a
       public site over plain http. */
    if (!$dev && filter_var($host, FILTER_VALIDATE_IP)) {
        $dev = false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Filter whether CargoTide treats this address as a development site.
     *
     * Returning false everywhere turns off every allowance below: a private address is then
     * refused, plain http is refused, and a certificate must verify.
     *
     * @param bool   $dev Whether this looks like a development site.
     * @param string $url Target address.
     */
    return (bool) apply_filters('sitepack_is_dev_host', $dev, $url);
}

/**
 * Whether plain http is tolerated for this address.
 *
 * Only for a local development hostname. Nothing here makes it possible to send a credential
 * unencrypted to a real site by accident.
 *
 * @param string $url Target.
 * @return bool
 */
function sitepack_allow_insecure($url) {
    /**
     * Filter whether CargoTide may talk to this address without TLS.
     *
     * @param bool   $allow Whether to allow it.
     * @param string $url   Target address.
     */
    return (bool) apply_filters('sitepack_allow_insecure', sitepack_is_dev_host($url), $url);
}

/**
 * Whether this address is one we are willing to send a request to.
 *
 * `wp_http_validate_url()` refuses any host that resolves into a loopback or private range,
 * which is the right default for a URL a plugin was HANDED but the wrong one for an address an
 * administrator typed into this form on purpose: it makes a second site on the same machine
 * untestable. Core also short-circuits that rule when the target happens to be the same host as
 * `siteurl`, which is why the plugin's own site always worked and a second local site did not.
 *
 * For a development host the rest of core's rules are kept and only the private-address rule is
 * dropped. Everything else still has to hold: http or https, no credentials in the URL, and no
 * `:#?[]` smuggled into the host.
 *
 * @param string $url Target.
 * @return bool
 */
function sitepack_validate_url($url) {
    if (!sitepack_is_dev_host($url)) {
        return (bool) wp_http_validate_url($url);
    }

    $parts = wp_parse_url($url);
    if (empty($parts['host']) || empty($parts['scheme'])) {
        return false;
    }
    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    return false === strpbrk($parts['host'], ':#?[]');
}

/* --------------------------------------------------------------- transport */

/**
 * One request to a connection's site.
 *
 * @param array  $conn    Connection.
 * @param string $method  HTTP method.
 * @param string $path    Route path under the namespace, e.g. '/site'.
 * @param mixed  $body    Array (sent as JSON) or raw string.
 * @param array  $extra   Extra headers, and 'timeout'.
 * @return array|WP_Error Decoded body on success.
 */
function sitepack_remote($conn, $method, $path, $body = null, $extra = []) {
    $url = $conn['url'] . '/wp-json/' . SITEPACK_REST_NS . $path;

    $headers = [
        'X-CargoTide-Source'  => untrailingslashit(home_url()),
        'X-CargoTide-Version' => SITEPACK_VERSION,
        'Accept'              => 'application/json',
    ];

    $secret = sitepack_secret_decrypt(isset($conn['secret']) ? $conn['secret'] : '');
    if ('' === $secret) {
        return new WP_Error('sitepack_no_secret', __('This connection has no readable credential. Open it and enter one again.', 'cargotide-copy-page-to-another-site'));
    }

    if ('key' === (isset($conn['auth']) ? $conn['auth'] : 'app')) {
        $headers['X-CargoTide-Key'] = $secret;
    } else {
        $headers['Authorization'] = 'Basic ' . base64_encode($conn['user'] . ':' . $secret);
    }

    foreach ($extra as $k => $v) {
        if ('timeout' !== $k) { $headers[$k] = $v; }
    }

    /* A development site answers https with a certificate it signed itself, so verification
       fails with cURL error 60 and the connection looks broken when it is not. Verification is
       dropped for a development hostname ONLY: that is a name which cannot leave this machine
       or this network, so there is nobody in the middle to be fooled by. For every real
       address it stays on, and the filter below can put it back on everywhere. */
    $verify = !sitepack_is_dev_host($url);

    /**
     * Filter whether the TLS certificate must verify for this request.
     *
     * @param bool   $verify Whether to verify.
     * @param string $url    Target address.
     */
    $verify = (bool) apply_filters('sitepack_sslverify', $verify, $url);

    $args = [
        'method'      => $method,
        'timeout'     => isset($extra['timeout']) ? (int) $extra['timeout'] : SITEPACK_HTTP_TIMEOUT,
        'redirection' => 0,   // a redirect would replay the Authorization header at a new host
        'headers'     => $headers,
        'sslverify'   => $verify,
    ];

    if (is_array($body)) {
        $args['headers']['Content-Type'] = 'application/json';
        $args['body']                    = wp_json_encode($body);
    } elseif (is_string($body)) {
        $args['headers']['Content-Type'] = 'application/octet-stream';
        $args['body']                    = $body;
    }

    $res = wp_remote_request($url, $args);
    if (is_wp_error($res)) {
        /* translators: %s: transport error. */
        return new WP_Error('sitepack_http', sprintf(__('Could not reach the site: %s', 'cargotide-copy-page-to-another-site'), $res->get_error_message()));
    }

    $code = (int) wp_remote_retrieve_response_code($res);
    $raw  = (string) wp_remote_retrieve_body($res);
    $json = json_decode($raw, true);

    if ($code >= 200 && $code < 300) {
        return is_array($json) ? $json : [];
    }

    return new WP_Error(
        'sitepack_remote_' . $code,
        sitepack_remote_message($code, $json, $conn),
        ['status' => $code]
    );
}

/**
 * Turn a remote failure into something a person can act on.
 *
 * The generic "the server responded 401" is useless here, because every one of these has exactly
 * one likely cause and a different fix.
 *
 * @param int        $code HTTP status.
 * @param array|null $json Decoded body.
 * @param array      $conn Connection.
 * @return string
 */
function sitepack_remote_message($code, $json, $conn) {
    $said = (is_array($json) && !empty($json['message'])) ? wp_strip_all_tags((string) $json['message']) : '';

    switch ($code) {
        case 401:
            return 'app' === $conn['auth']
                ? __('The site refused that username and application password. Check the username, and create a fresh application password on the far site; they cannot be read back after they are shown.', 'cargotide-copy-page-to-another-site')
                : __('The site refused that pairing key. Generate a fresh one on the far site, under Settings, and copy it in here while it is on screen.', 'cargotide-copy-page-to-another-site');
        case 403:
            return $said ? $said : __('That account reached the site but is not allowed to import content there.', 'cargotide-copy-page-to-another-site');
        case 404:
            return __('No CargoTide endpoint at that address. Install and activate CargoTide on the far site, and switch on "Let another site push content here" in its Settings.', 'cargotide-copy-page-to-another-site');
        case 413:
            return $said ? $said : __('The far site rejected the upload as too large.', 'cargotide-copy-page-to-another-site');
        case 429:
            return __('The far site is refusing new attempts for a while after repeated failures. Wait a few minutes.', 'cargotide-copy-page-to-another-site');
        default:
            /* translators: 1: HTTP status code, 2: message from the far site. */
            return trim(sprintf(__('The site answered %1$d. %2$s', 'cargotide-copy-page-to-another-site'), $code, $said));
    }
}

/**
 * Handshake, used by the Test connection button.
 *
 * @param array $conn Connection.
 * @return array|WP_Error
 */
function sitepack_remote_hello($conn) {
    $info = sitepack_remote($conn, 'GET', '/site');
    if (is_wp_error($info)) { return $info; }

    if ((int) (isset($info['format']) ? $info['format'] : 0) !== SITEPACK_FORMAT) {
        return new WP_Error('sitepack_format', sprintf(
            /* translators: 1: format on the far site, 2: format here. */
            __('That site speaks package format %1$s and this one speaks %2$s. Update CargoTide on the older side before pushing.', 'cargotide-copy-page-to-another-site'),
            isset($info['format']) ? $info['format'] : '?',
            SITEPACK_FORMAT
        ));
    }
    return $info;
}

/* -------------------------------------------------------------- the upload */

/**
 * Open a transfer for a package file.
 *
 * The checksum is taken here, before a byte moves, and checked on the far side after the last
 * byte lands. Everything in between can fail freely.
 *
 * @param array  $conn Connection.
 * @param string $file Absolute path to the zip.
 * @return array|WP_Error
 */
function sitepack_push_open($conn, $file) {
    if (!is_file($file)) {
        return new WP_Error('sitepack_push', __('That package is no longer on disk. Build it again.', 'cargotide-copy-page-to-another-site'));
    }

    $hello = sitepack_remote_hello($conn);
    if (is_wp_error($hello)) { return $hello; }

    $size  = (int) filesize($file);
    $chunk = max(256 * KB_IN_BYTES, min((int) $hello['chunk_size'], 4 * MB_IN_BYTES));
    $count = (int) max(1, ceil($size / $chunk));

    $open = sitepack_remote($conn, 'POST', '/transfer', [
        'name'   => basename($file),
        'size'   => $size,
        'sha256' => hash_file('sha256', $file),
        'chunks' => $count,
    ]);
    if (is_wp_error($open)) { return $open; }

    return [
        'transfer'   => $open['transfer'],
        'chunk_size' => $chunk,
        'chunks'     => $count,
        'size'       => $size,
        'file'       => $file,
        'target'     => $hello,
    ];
}

/**
 * Send one chunk.
 *
 * One chunk per HTTP request on purpose. A 25MB package in a single POST is refused outright by
 * a lot of shared hosting, and when it is not refused it is the request most likely to be killed
 * halfway by a proxy timeout, leaving nothing to resume from.
 *
 * @param array  $conn  Connection.
 * @param string $tx    Transfer id.
 * @param string $file  Package path.
 * @param int    $index Chunk index.
 * @param int    $chunk Chunk size.
 * @return array|WP_Error
 */
function sitepack_push_chunk($conn, $tx, $file, $index, $chunk) {
    if (!is_readable($file)) {
        return new WP_Error('sitepack_push', __('Could not read the package.', 'cargotide-copy-page-to-another-site'));
    }

    /* A RANGED read, which is the whole point of chunking: only this one slice is ever in
       memory, so a 25MB package costs a chunk of itself per request instead of all of it.
       WP_Filesystem has no ranged read, and reading the file whole to keep one slice would
       undo the thing chunking exists to do. Reading past the end gives '', which the next
       line already treats as the error it is. */
    $bytes = (string) @file_get_contents($file, false, null, $index * $chunk, $chunk);

    if ('' === $bytes) {
        return new WP_Error('sitepack_push', __('Read past the end of the package.', 'cargotide-copy-page-to-another-site'));
    }

    return sitepack_remote($conn, 'POST', '/transfer/' . $tx . '/chunk', $bytes, [
        'X-CargoTide-Chunk' => (string) (int) $index,
    ]);
}

/**
 * Ask the far site what applying the package would do.
 *
 * @param array  $conn Connection.
 * @param string $tx   Transfer id.
 * @return array|WP_Error
 */
function sitepack_push_plan($conn, $tx) {
    return sitepack_remote($conn, 'POST', '/transfer/' . $tx . '/plan', null, ['timeout' => SITEPACK_APPLY_TIMEOUT]);
}

/**
 * Apply it. The only call in this file that changes the other site.
 *
 * @param array  $conn Connection.
 * @param string $tx   Transfer id.
 * @return array|WP_Error
 */
function sitepack_push_apply($conn, $tx) {
    return sitepack_remote($conn, 'POST', '/transfer/' . $tx . '/apply', null, ['timeout' => SITEPACK_APPLY_TIMEOUT]);
}

/**
 * Abandon a transfer, so an interrupted push does not leave megabytes on the far site.
 *
 * @param array  $conn Connection.
 * @param string $tx   Transfer id.
 * @return array|WP_Error
 */
function sitepack_push_drop($conn, $tx) {
    return sitepack_remote($conn, 'DELETE', '/transfer/' . $tx);
}
