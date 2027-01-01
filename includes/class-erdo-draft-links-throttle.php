<?php
defined( 'ABSPATH' ) || exit;

/**
 * Rate limit for what preview visitors send (comments, notes, replies and
 * review decisions), shared by every route that writes on their behalf: each
 * of those also emails the link's owners, so none may be left open.
 */
class Erdo_Draft_Links_Throttle {

	/** Submissions allowed per link and visitor IP per window. */
	const POST_MAX    = 30;
	const POST_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Counts one submission. False once the visitor is over the limit.
	 */
	public static function allow_post( int $link_id ): bool {
		$key    = 'erdo_dl_posts_' . $link_id . '_' . md5( self::client_ip() );
		$posted = (int) get_transient( $key );
		if ( $posted >= self::POST_MAX ) {
			return false;
		}
		set_transient( $key, $posted + 1, self::POST_WINDOW );
		return true;
	}

	public static function error(): WP_Error {
		return new WP_Error( 'erdo_too_many', __( 'You have sent a lot of feedback in a short time. Please wait a few minutes.', 'erdo-draft-links' ), array( 'status' => 429 ) );
	}

	public static function client_ip(): string {
		// REMOTE_ADDR only — forwarded headers are client-controlled.
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
