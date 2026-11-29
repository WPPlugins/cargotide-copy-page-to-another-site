<?php
/**
 * Opt-in cleanup. Nothing is removed unless the site asked for it on the Settings tab.
 *
 * Content this plugin imported is never touched: it belongs to the site now, not to the tool
 * that carried it. Only this plugin's own settings and its working folder go.
 *
 * @package CargoTide
 */

if (!defined('WP_UNINSTALL_PLUGIN')) { die; }

$sitepack_optin = get_option('sitepack_delete_data_on_uninstall');
if (!$sitepack_optin) { return; }

/* READ FIRST, DELETE SECOND. The working folder's name is stored in an option, so reading it
   after the options have gone would leave the folder on disk for ever with no way to find it
   again. Falls back to the plain name for an install made before the folder was randomised. */
$sitepack_folder = get_option('sitepack_dir');
if (!is_string($sitepack_folder) || '' === $sitepack_folder) {
    $sitepack_folder = 'cargotide';
}

/* The option names are listed in the schema, so this loop can only ever touch options this
   plugin owns. It never guesses by prefix and never removes a foreign option. */
require_once plugin_dir_path(__FILE__) . 'includes/settings-schema.php';

foreach (sitepack_get_option_names() as $sitepack_name) {
    delete_option($sitepack_name);
}

/* Not a user setting, so it is deliberately not in the schema: it must never appear on the
   settings screen or be sanitised as one. Named explicitly here, for the same reason the
   loop above refuses to sweep by prefix. */
delete_option('sitepack_dir');

/* The uid stamps are how a second push finds what it updated last time, and the push stamps
   are what a conflict check compares against. Both are only useful while the plugin is
   installed. The content itself keeps every field that belongs to it. */
delete_post_meta_by_key('_sitepack_uid');
delete_post_meta_by_key('_sitepack_pushed_at');
delete_post_meta_by_key('_sitepack_pushed_from');

/* Cached catalog lookups and per-user panel dismissals. Named individually rather than
   swept by prefix, for the same reason the options are. */
delete_transient('sitepack_our_plugins');
delete_transient('sitepack_store_addons');

foreach (get_users(['fields' => 'ID']) as $sitepack_uid) {
    delete_transient('sitepack_upgrade_dismissed_' . $sitepack_uid);
    delete_transient('sitepack_key_reveal_' . $sitepack_uid);
}

/* Packages, rollback snapshots and logs, all under one folder inside uploads. */
$sitepack_uploads = wp_get_upload_dir();
$sitepack_dir     = trailingslashit($sitepack_uploads['basedir']) . $sitepack_folder;

if (is_dir($sitepack_dir)) {
    /* Through WP_Filesystem rather than rmdir(), so it obeys the site's configured transport. */
    require_once ABSPATH . 'wp-admin/includes/file.php';
    WP_Filesystem();

    global $wp_filesystem;
    if ($wp_filesystem) {
        $wp_filesystem->delete($sitepack_dir, true);
    }
}
