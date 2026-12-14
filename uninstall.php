<?php
/**
 * Removes Plumb's undo backups when the plugin is deleted.
 *
 * @package Plumb
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_post_meta_by_key( '_plumb_backup' );
