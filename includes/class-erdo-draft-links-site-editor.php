<?php
defined( 'ABSPATH' ) || exit;

/**
 * Site Editor → Pages (and every other screen built on entity fields, such
 * as Quick Edit): a "Client review" column that can be switched on in the
 * view options, and a "Copy share link" action. Needs WordPress 7.2; older
 * versions don't have these APIs and simply skip it.
 */
class Erdo_Draft_Links_Site_Editor {

	const ORIGIN = 'erdo-draft-links';
	const MODULE = 'erdo-draft-links/entity';
	const FIELD  = 'erdo_draft_review';
	const ACTION = 'erdo-copy-share-link';

	private Erdo_Draft_Links_Review $review;

	public function __construct( Erdo_Draft_Links_Review $review ) {
		$this->review = $review;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) || ! function_exists( 'wp_register_entity_actions' ) ) {
			return;
		}
		$loader->add_action( 'init', $this, 'register_module' );
		$loader->add_action( 'rest_api_init', $this, 'register_rest_field' );
		$loader->add_action( 'wp_entity_fields_api_init', $this, 'register_fields' );
		$loader->add_action( 'wp_entity_actions_api_init', $this, 'register_actions' );
	}

	/**
	 * @return string[]
	 */
	private function post_types(): array {
		return array_values( array_filter( Erdo_Draft_Links_Post_Types::get_supported(), static fn( $type ) => is_post_type_viewable( $type ) && get_post_type_object( $type )->show_in_rest ) );
	}

	public function register_module(): void {
		wp_register_script_module( self::MODULE, plugins_url( 'assets/js/entity.js', ERDO_DRAFT_LINKS_PLUGIN_FILE ), array(), ERDO_DRAFT_LINKS_VERSION );
		if ( function_exists( 'wp_set_script_module_translations' ) ) {
			wp_set_script_module_translations( self::MODULE, 'erdo-draft-links', ERDO_DRAFT_LINKS_PLUGIN_DIR . 'languages' );
		}
	}

	/**
	 * Only for people who can edit the post; reads post meta that WordPress
	 * has loaded for the whole list already.
	 */
	public function register_rest_field(): void {
		register_rest_field(
			$this->post_types(),
			self::FIELD,
			array(
				'get_callback' => fn( $item ) => current_user_can( 'edit_post', (int) $item['id'] ) ? $this->label( (int) $item['id'] ) : '',
				'schema'       => array(
					'description' => __( 'Latest client review decision.', 'erdo-draft-links' ),
					'type'        => 'string',
					'context'     => array( 'edit' ),
					'readonly'    => true,
				),
			)
		);
	}

	private function label( int $post_id ): string {
		$review = $this->review->get_post_review( $post_id );
		if ( ! $review ) {
			return '';
		}
		if ( Erdo_Draft_Links_DB::REVIEW_APPROVED === $review['status'] ) {
			return $review['is_stale'] ? __( 'Approved, then edited', 'erdo-draft-links' ) : __( 'Approved', 'erdo-draft-links' );
		}
		return __( 'Changes requested', 'erdo-draft-links' );
	}

	public function register_fields(): void {
		foreach ( $this->post_types() as $post_type ) {
			wp_register_entity_fields(
				self::ORIGIN,
				'postType',
				$post_type,
				array(
					array(
						'id'            => self::FIELD,
						'type'          => 'text',
						'label'         => __( 'Client review', 'erdo-draft-links' ),
						'readOnly'      => true,
						'enableSorting' => false,
					),
				),
				self::MODULE
			);
		}
	}

	public function register_actions(): void {
		foreach ( $this->post_types() as $post_type ) {
			wp_register_entity_actions(
				self::ORIGIN,
				'postType',
				$post_type,
				array(
					array(
						'id'    => self::ACTION,
						'label' => __( 'Copy share link', 'erdo-draft-links' ),
					),
				),
				self::MODULE
			);
		}
	}
}
