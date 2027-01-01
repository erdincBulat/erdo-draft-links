<?php
defined( 'ABSPATH' ) || exit;

/**
 * Links that show the changes to a published post before they go live.
 *
 * WordPress keeps edits that weren't published yet in an autosave next to
 * the post. A link with the "pending" source shows the newest autosave as
 * long as it is newer than the published version; once the changes are
 * published (or thrown away) the same link shows the live post.
 */
class Erdo_Draft_Links_Pending {

	/** Page builder data kept as post meta, which autosaves carry too. */
	const BUILDER_META = array( '_elementor_data', '_elementor_page_settings', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version' );

	/** @var array<int, WP_Post|null> */
	private static array $revisions = array();

	private static ?WP_Post $active = null;

	/**
	 * The newest unpublished version of a post, or null if there is none.
	 */
	public static function revision( int $post_id ): ?WP_Post {
		if ( array_key_exists( $post_id, self::$revisions ) ) {
			return self::$revisions[ $post_id ];
		}

		$post  = get_post( $post_id );
		$found = null;
		if ( $post ) {
			$autosaves = get_posts(
				array(
					'post_type'        => 'revision',
					'post_status'      => 'inherit',
					'post_parent'      => $post_id,
					'name'             => $post_id . '-autosave-v1',
					'posts_per_page'   => 1,
					'orderby'          => 'modified',
					'order'            => 'DESC',
					'suppress_filters' => false,
					'no_found_rows'    => true,
				)
			);
			if ( $autosaves && $autosaves[0]->post_modified_gmt > $post->post_modified_gmt && self::differs( $autosaves[0], $post ) ) {
				$found = $autosaves[0];
			}
		}

		self::$revisions[ $post_id ] = $found;
		return $found;
	}

	private static function differs( WP_Post $autosave, WP_Post $post ): bool {
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( normalize_whitespace( $autosave->$field ) !== normalize_whitespace( $post->$field ) ) {
				return true;
			}
		}
		foreach ( self::meta_keys( $post ) as $key ) {
			if ( metadata_exists( 'post', $autosave->ID, $key ) && get_metadata_raw( 'post', $autosave->ID, $key, true ) !== get_metadata_raw( 'post', $post->ID, $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return string[]
	 */
	private static function meta_keys( WP_Post $post ): array {
		return array_unique( array_merge( self::BUILDER_META, wp_post_revision_meta_keys( $post->post_type ) ) );
	}

	public static function is_pending( object $link ): bool {
		return Erdo_Draft_Links_DB::SOURCE_PENDING === (string) ( $link->source ?? '' );
	}

	/**
	 * When what this link shows was last changed (GMT). Decides whether an
	 * approval is out of date and tells open pages to offer a reload.
	 */
	public static function modified( object $link ): string {
		$revision = self::is_pending( $link ) ? self::revision( (int) $link->post_id ) : null;
		return $revision ? $revision->post_modified_gmt : (string) get_post_field( 'post_modified_gmt', (int) $link->post_id );
	}

	/**
	 * Puts the unpublished version into a preview query's result.
	 *
	 * @param WP_Post[] $posts
	 * @return WP_Post[]
	 */
	public static function apply( array $posts, object $link ): array {
		$revision = self::is_pending( $link ) ? self::revision( (int) $link->post_id ) : null;
		if ( ! $revision ) {
			return $posts;
		}
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && (int) $post->ID === (int) $link->post_id ) {
				$post->post_title   = $revision->post_title;
				$post->post_content = $revision->post_content;
				$post->post_excerpt = $revision->post_excerpt;
				if ( null === self::$active ) {
					add_filter( 'get_post_metadata', array( self::class, 'filter_meta' ), 10, 4 );
					// Builders save what they render (HTML, CSS) next to the post.
					// From here on that would be unpublished content, so this
					// request may not write anything to the live post.
					foreach ( array( 'add', 'update', 'delete' ) as $operation ) {
						add_filter( "{$operation}_post_metadata", array( self::class, 'block_meta_write' ), PHP_INT_MAX, 2 );
					}
					add_filter( 'elementor/frontend/builder_content/before_enqueue_css_file', array( self::class, 'use_preview_css' ) );
				}
				self::$active = $revision;
			}
		}
		return $posts;
	}

	/**
	 * @param mixed $check
	 * @param mixed $object_id
	 * @return mixed False stops the write.
	 */
	public static function block_meta_write( $check, $object_id ) {
		return null !== self::$active && (int) $object_id === (int) self::$active->post_parent ? false : $check;
	}

	/**
	 * Elementor's own class for previews: built from the autosave, kept in
	 * memory and printed on the page.
	 *
	 * @param mixed $css_file
	 * @return mixed
	 */
	public static function use_preview_css( $css_file ) {
		if ( null === self::$active || ! class_exists( 'Elementor\Core\Files\CSS\Post_Preview' ) || ! is_object( $css_file ) || ! method_exists( $css_file, 'get_post_id' ) || (int) $css_file->get_post_id() !== (int) self::$active->post_parent ) {
			return $css_file;
		}
		// It would use the live page's CSS file name, so print the styles on the
		// page for just this one call (the next filter runs right after it).
		add_filter( 'pre_option_elementor_css_print_method', array( self::class, 'print_css_inline' ) );
		add_filter( 'elementor/frontend/builder_content/before_print_css', array( self::class, 'end_inline_css' ) );
		return \Elementor\Core\Files\CSS\Post_Preview::create( self::$active->ID );
	}

	public static function print_css_inline(): string {
		return 'internal';
	}

	/**
	 * @param mixed $with_css
	 * @return mixed
	 */
	public static function end_inline_css( $with_css ) {
		remove_filter( 'pre_option_elementor_css_print_method', array( self::class, 'print_css_inline' ) );
		return $with_css;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_meta( $value, $object_id, $meta_key, $single ) {
		if ( null === self::$active || (int) $object_id !== (int) self::$active->post_parent || ! is_string( $meta_key ) || '' === $meta_key ) {
			return $value;
		}
		// Elementor's rendered HTML belongs to the published version…
		if ( '_elementor_element_cache' === $meta_key ) {
			return $single ? '' : array();
		}
		// …and so does its CSS file. "empty" makes Elementor skip it instead of
		// rebuilding it from unpublished data; use_preview_css() adds the right one.
		if ( '_elementor_css' === $meta_key ) {
			return array( array( 'status' => 'empty' ) );
		}
		if ( ! in_array( $meta_key, self::meta_keys( get_post( self::$active->post_parent ) ?? self::$active ), true ) || ! metadata_exists( 'post', self::$active->ID, $meta_key ) ) {
			return $value;
		}
		$stored = get_metadata_raw( 'post', self::$active->ID, $meta_key, $single );
		return $single ? array( $stored ) : $stored;
	}
}
