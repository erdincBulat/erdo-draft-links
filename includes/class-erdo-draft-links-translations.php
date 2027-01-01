<?php
defined( 'ABSPATH' ) || exit;

/**
 * Fills the gaps in translate.wordpress.org language packs with the
 * translations that ship with the plugin.
 *
 * WordPress loads one source per language: a pack with a handful of strings
 * (packs are published long before they are complete) hides the plugin's own,
 * complete files. Strings in the pack still win; the rest come from
 * languages/. Editor scripts don't need this: their JSON is read from the
 * plugin's folder first (wp_set_script_translations() gets the path).
 */
class Erdo_Draft_Links_Translations {

	const DOMAIN = 'erdo-draft-links';

	/**
	 * Called while the plugin file loads, before anything is translated.
	 */
	public static function register(): void {
		add_filter( 'load_translation_file', array( self::class, 'add_bundled_file' ), 10, 3 );
	}

	/**
	 * Files loaded for the same text domain are searched in order, so load the
	 * pack first and ours right behind it. WordPress then finds the pack
	 * already loaded and carries on.
	 *
	 * @param string      $file
	 * @param string      $domain
	 * @param string|null $locale
	 * @return string
	 */
	public static function add_bundled_file( $file, $domain, $locale = null ) {
		if ( self::DOMAIN !== $domain || ! $locale || self::is_bundled( (string) $file ) || ! is_readable( (string) $file ) ) {
			return $file;
		}
		$bundled = self::dir() . self::DOMAIN . '-' . $locale . '.mo';
		if ( is_readable( $bundled ) ) {
			$controller = WP_Translation_Controller::get_instance();
			if ( $controller->load_file( $file, $domain, $locale ) ) {
				$controller->load_file( $bundled, $domain, $locale );
			}
		}
		return $file;
	}

	private static function dir(): string {
		return ERDO_DRAFT_LINKS_PLUGIN_DIR . 'languages/';
	}

	private static function is_bundled( string $file ): bool {
		return str_starts_with( wp_normalize_path( $file ), wp_normalize_path( self::dir() ) );
	}
}
