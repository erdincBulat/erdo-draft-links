<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Share for review" in the admin bar while an editor looks at a page of the
 * site: copies the page's newest working link, or creates one.
 */
class Erdo_Draft_Links_Admin_Bar {

	private Erdo_Draft_Links_DB $db;

	public function __construct( Erdo_Draft_Links_DB $db ) {
		$this->db = $db;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		$loader->add_action( 'admin_bar_menu', $this, 'add_node', 81, 1 );
		$loader->add_action( 'wp_enqueue_scripts', $this, 'enqueue' );
	}

	private function post_id(): int {
		if ( is_admin() || ! is_admin_bar_showing() || ! is_singular( Erdo_Draft_Links_Post_Types::get_supported() ) || Erdo_Draft_Links_Frontend::previewed_post_id() ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();
		return $post_id && current_user_can( 'edit_post', $post_id ) ? $post_id : 0;
	}

	public function add_node( WP_Admin_Bar $bar ): void {
		if ( ! $this->post_id() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'erdo-draft-links',
				'title' => esc_html__( 'Share for review', 'erdo-draft-links' ),
				'href'  => '#',
				'meta'  => array( 'title' => __( 'Copy a private review link to this page', 'erdo-draft-links' ) ),
			)
		);
	}

	public function enqueue(): void {
		$post_id = $this->post_id();
		if ( ! $post_id ) {
			return;
		}
		wp_enqueue_script(
			'erdo-draft-links-admin-bar',
			plugins_url( 'assets/js/admin-bar.js', ERDO_DRAFT_LINKS_PLUGIN_FILE ),
			array( 'wp-a11y' ),
			ERDO_DRAFT_LINKS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'erdo-draft-links-admin-bar',
			'erdoDraftBar',
			array(
				'url'    => esc_url_raw( rest_url( 'erdo-draft-links/v1/link/' . $post_id ) ),
				'nonce'  => wp_create_nonce( 'wp_rest' ),
				'expiry' => Erdo_Draft_Links_Settings::get( 'default_expiry' ),
				'i18n'   => array(
					'copied' => __( 'Review link copied', 'erdo-draft-links' ),
					'busy'   => __( 'Creating link…', 'erdo-draft-links' ),
					'error'  => __( 'Could not create the link', 'erdo-draft-links' ),
					'manual' => __( 'Copy this link:', 'erdo-draft-links' ),
				),
			)
		);
	}
}
