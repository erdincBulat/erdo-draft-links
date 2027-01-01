<?php
defined( 'ABSPATH' ) || exit;

/**
 * Sends a share link to a reviewer by email from the editor, and optionally
 * reminds them once if they haven't decided yet.
 */
class Erdo_Draft_Links_Invites {

	/** Invitations one user may send per hour. */
	const MAX_PER_HOUR = 30;

	private Erdo_Draft_Links_DB $db;
	private Erdo_Draft_Links_Token $token;
	private Erdo_Draft_Links_Notifications $notifications;

	public function __construct( Erdo_Draft_Links_DB $db, Erdo_Draft_Links_Token $token, Erdo_Draft_Links_Notifications $notifications ) {
		$this->db            = $db;
		$this->token         = $token;
		$this->notifications = $notifications;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		$loader->add_action( 'rest_api_init', $this, 'register_rest_routes' );
		$loader->add_action( Erdo_Draft_Links_Cron::EXPIRY_HOOK, $this, 'send_reminders' );
	}

	/**
	 * Whether the current user may email links. Editing a post is not enough:
	 * contributors shouldn't be able to send mail to anyone from your site.
	 */
	public static function can_invite( int $post_id ): bool {
		/**
		 * Filters who may send share links by email.
		 *
		 * @param bool $allowed Default: can edit the post and publish posts.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'erdo_draft_links_can_invite', current_user_can( 'edit_post', $post_id ) && current_user_can( 'publish_posts' ), $post_id );
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'erdo-draft-links/v1',
			'/link/(?P<post_id>\d+)/invite',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_invite' ),
				'permission_callback' => static fn( WP_REST_Request $request ) => self::can_invite( (int) $request['post_id'] ),
				'args'                => array(
					'post_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'link_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'email'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'message' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'remind'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_invite( WP_REST_Request $request ) {
		$link = $this->db->get_link_by_id( (int) $request['link_id'] );
		if ( ! $link || (int) $link->post_id !== (int) $request['post_id'] ) {
			return new WP_Error( 'erdo_not_found', __( 'This link does not belong to that post.', 'erdo-draft-links' ), array( 'status' => 404 ) );
		}
		$url = $link->is_active && ! $this->token->is_expired( $link->expires_at ) ? $this->token->link_url( $link ) : '';
		if ( '' === $url ) {
			return new WP_Error( 'erdo_dead_link', __( 'This link no longer works. Create a new one first.', 'erdo-draft-links' ), array( 'status' => 400 ) );
		}
		$email = sanitize_email( (string) $request['email'] );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'erdo_bad_email', __( 'Please enter a valid email address.', 'erdo-draft-links' ), array( 'status' => 400 ) );
		}

		$throttle = 'erdo_dl_invites_' . get_current_user_id();
		$sent     = (int) get_transient( $throttle );
		if ( $sent >= self::MAX_PER_HOUR ) {
			return new WP_Error( 'erdo_too_many', __( 'You have sent a lot of invitations. Please wait an hour.', 'erdo-draft-links' ), array( 'status' => 429 ) );
		}
		set_transient( $throttle, $sent + 1, HOUR_IN_SECONDS );

		if ( ! $this->notifications->invite( $link, $email, $url, mb_substr( trim( (string) $request['message'] ), 0, 3000 ), wp_get_current_user() ) ) {
			return new WP_Error( 'erdo_mail_failed', __( 'The email could not be sent. Check your site’s email settings, or copy the link and send it yourself.', 'erdo-draft-links' ), array( 'status' => 500 ) );
		}

		$this->db->update_link(
			(int) $link->id,
			array(
				'invited_email' => $email,
				'invited_at'    => gmdate( 'Y-m-d H:i:s' ),
				'remind'        => $request['remind'] ? 1 : 0,
				'reminded_at'   => null,
			)
		);

		return rest_ensure_response(
			array(
				'invited_email' => $email,
				'remind'        => (bool) $request['remind'],
			)
		);
	}

	public function send_reminders(): void {
		foreach ( $this->db->get_links_to_remind() as $link ) {
			// Mark first: a mail failure must not turn into an hourly email loop.
			$this->db->update_link( (int) $link->id, array( 'reminded_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			$url  = $this->token->link_url( $link );
			$post = get_post( (int) $link->post_id );
			if ( '' !== $url && $post && 'trash' !== $post->post_status ) {
				$this->notifications->remind_reviewer( $link, $url );
			}
		}
	}
}
