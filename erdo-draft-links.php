<?php
/**
 * Plugin Name:       Erdo Draft Links – Share Drafts for Client Review & Approval
 * Plugin URI:        https://wordpress.org/plugins/erdo-draft-links/
 * Description:       Share drafts with clients through secure, expiring links — no login needed. Collect comments, notes pinned to the page and approve/request-changes decisions.
 * Version:           2.2.0
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            Erdinc Bulat
 * Author URI:        https://erdincbulat.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       erdo-draft-links
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'ERDO_DRAFT_LINKS_VERSION',     '2.2.0' );
define( 'ERDO_DRAFT_LINKS_DB_VERSION',  '2.1.0' );
define( 'ERDO_DRAFT_LINKS_PLUGIN_FILE', __FILE__ );
define( 'ERDO_DRAFT_LINKS_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );

spl_autoload_register( function ( string $class ): void {
	if ( strpos( $class, 'Erdo_Draft_Links_' ) !== 0 ) {
		return;
	}
	$file = ERDO_DRAFT_LINKS_PLUGIN_DIR . 'includes/class-' .
	        strtolower( str_replace( '_', '-', $class ) ) . '.php';
	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

// Bundled translations (languages/) as a fallback: WordPress loads
// translate.wordpress.org language packs on its own, but only looks inside
// the plugin folder when told to. A language pack, if present, comes first
// and the bundled files fill in what it is missing.
if ( isset( $GLOBALS['wp_textdomain_registry'] ) && method_exists( $GLOBALS['wp_textdomain_registry'], 'set_custom_path' ) ) {
	$GLOBALS['wp_textdomain_registry']->set_custom_path( 'erdo-draft-links', ERDO_DRAFT_LINKS_PLUGIN_DIR . 'languages' );
}
Erdo_Draft_Links_Translations::register();

register_activation_hook( __FILE__, static function (): void {
	Erdo_Draft_Links_DB::activate();
	Erdo_Draft_Links_Cron::schedule();
	// The /review/ rewrite rule is registered on init, after this hook.
	update_option( Erdo_Draft_Links_Migrator::FLUSH_RULES_OPTION, 1 );
} );

register_deactivation_hook( __FILE__, static function (): void {
	Erdo_Draft_Links_DB::deactivate();
	Erdo_Draft_Links_Cron::unschedule();
	// Our rule is still registered during this request, so a flush would keep
	// it; dropping the cache makes WP rebuild the rules without the plugin.
	delete_option( 'rewrite_rules' );
} );

add_action( 'plugins_loaded', function (): void {
	$loader        = new Erdo_Draft_Links_Loader();
	$db            = Erdo_Draft_Links_DB::get_instance();
	$token         = new Erdo_Draft_Links_Token();
	$session       = new Erdo_Draft_Links_Session( $db, $token );
	$notifications = new Erdo_Draft_Links_Notifications();
	$digest        = new Erdo_Draft_Links_Digest( $db, $notifications );
	$review        = new Erdo_Draft_Links_Review( $db, $session, $notifications, $digest );
	$admin         = new Erdo_Draft_Links_Admin( $db, $token, $review );
	$feedback_api  = new Erdo_Draft_Links_Feedback_Api( $db, $review );
	$visitor_api   = new Erdo_Draft_Links_Visitor_Api( $db, $token, $session, $review, $notifications, $digest );
	$frontend      = new Erdo_Draft_Links_Frontend( $db, $token, $session, new Erdo_Draft_Links_Status_Page(), $notifications, $review, $digest );
	$cron          = new Erdo_Draft_Links_Cron( $db, $notifications, $digest );
	$privacy       = new Erdo_Draft_Links_Privacy( $db );
	$abilities     = new Erdo_Draft_Links_Abilities();
	$ai            = new Erdo_Draft_Links_AI( $db, $token );
	$compat        = new Erdo_Draft_Links_Compat();
	$invites       = new Erdo_Draft_Links_Invites( $db, $token, $notifications );
	$admin_bar     = new Erdo_Draft_Links_Admin_Bar( $db );
	$summary       = new Erdo_Draft_Links_Summary( $db, $notifications );
	$test_message  = new Erdo_Draft_Links_Test_Message( $notifications );
	$site_editor   = new Erdo_Draft_Links_Site_Editor( $review );

	( new Erdo_Draft_Links_Migrator( $db, $token ) )->maybe_upgrade();
	$review->register( $loader );
	$digest->register( $loader );
	$admin->register( $loader );

	// wp-admin screens: not even loaded for site visitors or REST requests.
	if ( is_admin() ) {
		$settings = new Erdo_Draft_Links_Settings();
		$settings->register( $loader );
		( new Erdo_Draft_Links_Admin_Pages( $db, $token, $review, $settings ) )->register( $loader );
		( new Erdo_Draft_Links_Post_List( $db, $token, $review ) )->register( $loader );
		( new Erdo_Draft_Links_Dashboard( $db ) )->register( $loader );
	}

	$feedback_api->register( $loader );
	$visitor_api->register( $loader );
	$frontend->register( $loader );
	$cron->register( $loader );
	$privacy->register( $loader );
	$abilities->register( $loader );
	$ai->register( $loader );
	$compat->register( $loader );
	$invites->register( $loader );
	$admin_bar->register( $loader );
	$site_editor->register( $loader );
	$summary->register( $loader );
	$test_message->register( $loader );
	$loader->run();

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		WP_CLI::add_command( 'erdo-draft-links', new Erdo_Draft_Links_CLI( $db, $token ) );
	}
} );
