<?php
/**
 * Remove plugin settings on uninstall. Order meta/notes are kept as an audit trail.
 *
 * @package OrderCanon
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'ordercanon_settings' );
