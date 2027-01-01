<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small integrations with plugins that otherwise get in the way of a
 * review link:
 *
 * - Page caches that answer before WordPress runs are told to skip visitors
 *   who carry a review cookie, so a reviewer never gets the cached public
 *   copy of a page — and what a reviewer sees is never stored for others.
 *   Our responses are also marked uncacheable (DONOTCACHEPAGE, no-store,
 *   X-LiteSpeed-Cache-Control), but not every cache honours that: WP Fastest
 *   Cache ignores DONOTCACHEPAGE, so there the cookie rule is what protects
 *   private pages.
 * - Coming-soon and maintenance modes let invited reviewers see the one page
 *   their link is for.
 * - Yoast SEO's "remove unregistered URL parameters" would redirect our
 *   ?erdo_token= / ?erdo_preview= URLs away; both are allowed.
 */
class Erdo_Draft_Links_Compat {

	/** Bumped when the cookie rules change, so they are re-applied once. */
	const RULES_VERSION = 2;
	const RULES_OPTION  = 'erdo_draft_link_cache_rules';
	const COOKIE        = 'erdo_draft_link_';

	/** Cache Enabler uses this when its own "excluded cookies" is empty. */
	const CACHE_ENABLER_DEFAULT = '/^(wp-postpass|wordpress_logged_in|comment_author)_/';
	const CACHE_ENABLER_OURS    = '/^(wp-postpass|wordpress_logged_in|comment_author|erdo_draft_link)_/';

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		$loader->add_filter( 'rocket_cache_reject_cookies', $this, 'reject_cookie' );
		$loader->add_filter( 'sgo_bypass_cookies', $this, 'reject_cookie' );
		$loader->add_filter( 'Yoast\WP\SEO\allowlist_permalink_vars', $this, 'allow_query_vars' );
		$loader->add_filter( 'autoptimize_filter_noptimize', $this, 'let_reviewer_through' );
		$loader->add_filter( 'woocommerce_coming_soon_exclude', $this, 'let_reviewer_through' );
		$loader->add_filter( 'elementor/maintenance_mode/is_login_page', $this, 'let_reviewer_through' );
		$loader->add_action( 'template_redirect', $this, 'pass_client_preview_gate', 0 );
		$loader->add_filter( 'erdo_client_preview_block_rest_route', $this, 'keep_review_routes_open', 10, 2 );
		$loader->add_action( 'admin_init', $this, 'maybe_apply_cache_rules' );
	}

	/**
	 * Erdo Client Preview hides the whole site behind a maintenance page;
	 * someone with a draft link may see that one post.
	 */
	public function pass_client_preview_gate(): void {
		global $wp_filter;
		if ( ! class_exists( 'Erdo_Client_Preview_Frontend', false ) || ! Erdo_Draft_Links_Frontend::previewed_post_id() || empty( $wp_filter['template_redirect']->callbacks[1] ) ) {
			return;
		}
		foreach ( $wp_filter['template_redirect']->callbacks[1] as $callback ) {
			$function = $callback['function'];
			if ( is_array( $function ) && $function[0] instanceof Erdo_Client_Preview_Frontend && 'maybe_show_maintenance' === $function[1] ) {
				remove_action( 'template_redirect', $function, 1 );
			}
		}
	}

	/**
	 * The review bar's own routes check the preview cookie and nonce.
	 *
	 * @param mixed $blocked
	 * @param mixed $route
	 */
	public function keep_review_routes_open( $blocked, $route ): bool {
		return (bool) $blocked && ! preg_match( '#^/erdo-draft-links/v1/(thread|feedback|review)$#', (string) $route );
	}

	/**
	 * Only while the request shows the shared post itself; the rest of the
	 * site stays hidden from the reviewer too.
	 *
	 * @param mixed $skip
	 */
	public function let_reviewer_through( $skip ): bool {
		return (bool) $skip || Erdo_Draft_Links_Frontend::previewed_post_id() > 0;
	}

	/**
	 * WP Rocket and SiteGround Optimizer: cookie names (prefixes) to skip.
	 *
	 * @param string[] $cookies
	 * @return string[]
	 */
	public function reject_cookie( $cookies ): array {
		$cookies   = (array) $cookies;
		$cookies[] = self::COOKIE;
		return $cookies;
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function allow_query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = 'erdo_token';
		$vars[] = Erdo_Draft_Links_Frontend::PREVIEW_ARG;
		// Drafts split into pages use ?p=123&page=2, which Yoast would redirect
		// to an address that doesn't exist. Only relevant for reviewers.
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( str_starts_with( (string) $name, self::COOKIE ) ) {
				$vars[] = 'page';
				break;
			}
		}
		return $vars;
	}

	/**
	 * These caches keep their rules in generated config files, so the cookie
	 * only takes effect once those are rewritten. Done once per rules version,
	 * and again whenever the set of active caches changes.
	 */
	public function maybe_apply_cache_rules(): void {
		$applied = (int) get_option( self::RULES_OPTION, 0 );
		$active  = self::active_caches();
		if ( $applied >= self::RULES_VERSION && $active === (array) get_option( self::RULES_OPTION . '_for', array() ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Saved first: should one of these plugins fail, it isn't retried on
		// every admin page.
		update_option( self::RULES_OPTION, self::RULES_VERSION, true );
		update_option( self::RULES_OPTION . '_for', $active, true );

		foreach ( $active as $cache ) {
			self::set_rule( $cache, true );
		}
	}

	/**
	 * Takes our cookie back out of every cache's settings (on uninstall).
	 */
	public static function remove_rules(): void {
		foreach ( self::active_caches() as $cache ) {
			self::set_rule( $cache, false );
		}
		delete_option( self::RULES_OPTION );
		delete_option( self::RULES_OPTION . '_for' );
	}

	/**
	 * @return string[] Page caches we have rules for that are running.
	 */
	private static function active_caches(): array {
		$checks = array(
			'wp-rocket'        => defined( 'WP_ROCKET_VERSION' ),
			'wp-super-cache'   => function_exists( 'wpsc_add_cookie' ),
			'litespeed'        => defined( 'LSCWP_V' ) && class_exists( 'LiteSpeed\Conf' ) && method_exists( 'LiteSpeed\Conf', 'cls' ),
			'w3-total-cache'   => defined( 'W3TC' ) && class_exists( 'W3TC\Config' ),
			'siteground'       => class_exists( 'SiteGround_Optimizer\File_Cacher\File_Cacher' ) && method_exists( 'SiteGround_Optimizer\File_Cacher\File_Cacher', 'refresh_config' ),
			'cache-enabler'    => class_exists( 'Cache_Enabler' ),
			'wp-fastest-cache' => isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'modify_htaccess_for_exclude' ),
		);
		return array_keys( array_filter( $checks ) );
	}

	private static function set_rule( string $cache, bool $add ): void {
		switch ( $cache ) {
			case 'wp-rocket':
				if ( function_exists( 'rocket_generate_config_file' ) ) {
					rocket_generate_config_file();
				}
				if ( function_exists( 'flush_rocket_htaccess' ) ) {
					flush_rocket_htaccess();
				}
				break;

			case 'wp-super-cache':
				$add ? wpsc_add_cookie( self::COOKIE ) : ( function_exists( 'wpsc_delete_cookie' ) && wpsc_delete_cookie( self::COOKIE ) );
				break;

			// LiteSpeed's server cache answers before PHP runs; its "Do Not Cache
			// Cookies" list (Cache → Excludes) becomes a rewrite rule.
			case 'litespeed':
				$conf    = \LiteSpeed\Conf::cls();
				$current = (array) $conf->conf( 'cache-exc_cookies' );
				$new     = self::toggle( $current, $add );
				if ( $new !== $current ) {
					$conf->update_confs( array( 'cache-exc_cookies' => $new ) );
				}
				break;

			// Page Cache → "Rejected cookies".
			case 'w3-total-cache':
				$config  = new \W3TC\Config();
				$current = (array) $config->get_array( 'pgcache.reject.cookie' );
				$new     = self::toggle( $current, $add );
				if ( $new !== $current ) {
					$config->set( 'pgcache.reject.cookie', $new );
					$config->save();
				}
				break;

			// The list itself comes from the sgo_bypass_cookies filter.
			case 'siteground':
				if ( get_option( 'siteground_optimizer_file_caching' ) ) {
					\SiteGround_Optimizer\File_Cacher\File_Cacher::get_instance()->refresh_config();
				}
				break;

			// "Excluded cookies" is one regular expression. A custom one is left
			// to its owner, apart from adding ours as an alternative.
			case 'cache-enabler':
				$settings = get_option( 'cache_enabler' );
				if ( ! is_array( $settings ) ) {
					break;
				}
				$current = (string) ( $settings['excluded_cookies'] ?? '' );
				if ( $add && false === strpos( $current, 'erdo_draft_link' ) ) {
					$settings['excluded_cookies'] = '' === $current || self::CACHE_ENABLER_DEFAULT === $current
						? self::CACHE_ENABLER_OURS
						: '/(?:' . trim( $current, '/' ) . ')|^erdo_draft_link_/';
				} elseif ( ! $add ) {
					$settings['excluded_cookies'] = self::CACHE_ENABLER_OURS === $current
						? ''
						: preg_replace( '#^/\(\?:(.*)\)\|\^erdo_draft_link_/$#', '/$1/', $current );
				}
				if ( ( $settings['excluded_cookies'] ?? '' ) !== $current ) {
					update_option( 'cache_enabler', $settings );
				}
				break;

			// Exclude → "Cookies", stored as a JSON list of rules.
			case 'wp-fastest-cache':
				$saved   = get_option( 'WpFastestCacheExclude' );
				$decoded = is_string( $saved ) ? json_decode( $saved, true ) : null;
				$rules   = is_array( $decoded ) ? $decoded : array();
				$others  = array_values( array_filter( $rules, static fn( $rule ) => ! is_array( $rule ) || self::COOKIE !== ( $rule['content'] ?? '' ) ) );
				if ( $add === ( count( $others ) < count( $rules ) ) ) {
					break;
				}
				if ( $add ) {
					$others[] = array(
						'prefix'  => 'contain',
						'content' => self::COOKIE,
						'type'    => 'cookie',
					);
				}
				$others ? update_option( 'WpFastestCacheExclude', wp_json_encode( $others ) ) : delete_option( 'WpFastestCacheExclude' );
				$GLOBALS['wp_fastest_cache']->modify_htaccess_for_exclude();
				break;
		}
	}

	private static function toggle( array $list, bool $add ): array {
		$list = array_values( array_diff( $list, array( self::COOKIE ) ) );
		if ( $add ) {
			$list[] = self::COOKIE;
		}
		return $list;
	}
}
