<?php
/**
 * Plugin Name: CargoTide - Copy Page to Another Site
 * Plugin URI:  https://wordpress.org/plugins/cargotide-copy-page-to-another-site/
 * Description: Package one post, page or product with every image it uses, then import it on another site or push it straight there. Keeps alt text, captions, media folders and page builder data intact.
 * Version:     1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:      ShoreZella
 * Author URI:  https://shorezella.com
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cargotide-copy-page-to-another-site
 * Domain Path: /languages
 *
 * @package CargoTide
 */

if (!defined('ABSPATH')) { exit; }

/*
 * The internal prefix is `sitepack_`, not `cargotide_`, on purpose: the house standard keeps the
 * code prefix independent of the brand so a rename never forces an option or symbol migration.
 * Only the text domain has to equal the slug.
 */
define('SITEPACK_VERSION', '1.0.0');
define('SITEPACK_PATH', plugin_dir_path(__FILE__));
define('SITEPACK_URL', plugin_dir_url(__FILE__));
define('SITEPACK_BASENAME', plugin_basename(__FILE__));
define('SITEPACK_PAGE', 'cargotide');

/** Package format. Bump only when a package built by an older version can no longer be read. */
define('SITEPACK_FORMAT', 1);

/** Sub-directory of wp-content/uploads that holds packages, rollbacks and logs. */
define('SITEPACK_DIR', 'cargotide');

require_once SITEPACK_PATH . 'includes/settings-schema.php';
require_once SITEPACK_PATH . 'includes/contract.php';
require_once SITEPACK_PATH . 'includes/integrations.php';
require_once SITEPACK_PATH . 'includes/children.php';
require_once SITEPACK_PATH . 'includes/commerce.php';
require_once SITEPACK_PATH . 'includes/media.php';
require_once SITEPACK_PATH . 'includes/package.php';
require_once SITEPACK_PATH . 'includes/import.php';
require_once SITEPACK_PATH . 'includes/receive.php';
require_once SITEPACK_PATH . 'includes/remote.php';
require_once SITEPACK_PATH . 'includes/admin-scripts.php';
require_once SITEPACK_PATH . 'includes/settings-callbacks.php';
require_once SITEPACK_PATH . 'includes/settings-page.php';
require_once SITEPACK_PATH . 'includes/plugins-tab.php';
require_once SITEPACK_PATH . 'includes/push-page.php';
require_once SITEPACK_PATH . 'includes/push-actions.php';
require_once SITEPACK_PATH . 'includes/activity.php';

/** "Copy content" link on the Plugins list row, pointing at the screen people actually use. */
add_filter('plugin_action_links_' . SITEPACK_BASENAME, function ($links) {
    array_unshift($links, sprintf(
        '<a href="%s">%s</a>',
        esc_url(admin_url('tools.php?page=' . SITEPACK_PAGE)),
        esc_html__('Copy content', 'cargotide-copy-page-to-another-site')
    ));
    return $links;
});
