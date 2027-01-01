<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Send a test" on the settings page. Many hosts drop email without an
 * error, and a mistyped webhook address fails silently too, so people can
 * check both before they rely on them.
 */
class Erdo_Draft_Links_Test_Message {

	private Erdo_Draft_Links_Notifications $notifications;

	public function __construct( Erdo_Draft_Links_Notifications $notifications ) {
		$this->notifications = $notifications;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		$loader->add_action( 'rest_api_init', $this, 'register_rest_routes' );
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'erdo-draft-links/v1',
			'/test-message',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_send' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'args'                => array(
					'channel' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'email', 'webhook' ),
					),
					// What is typed in the field, so it can be tried before saving.
					'url'     => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_send( WP_REST_Request $request ) {
		if ( 'webhook' === $request['channel'] ) {
			$url = Erdo_Draft_Links_Settings::valid_webhook( (string) $request['url'] );
			if ( '' === $url ) {
				return new WP_Error( 'erdo_bad_webhook', __( 'Enter a public https:// address first.', 'erdo-draft-links' ), array( 'status' => 400 ) );
			}
			$result = $this->notifications->test_webhook( $url );
			if ( is_wp_error( $result ) ) {
				/* translators: %s: technical error message */
				return new WP_Error( 'erdo_webhook_failed', sprintf( __( 'The address could not be reached: %s', 'erdo-draft-links' ), $result->get_error_message() ), array( 'status' => 502 ) );
			}
			if ( $result < 200 || $result > 299 ) {
				/* translators: %d: HTTP status code, e.g. 404 */
				return new WP_Error( 'erdo_webhook_failed', sprintf( __( 'The address answered with error %d. Check that it is copied completely.', 'erdo-draft-links' ), $result ), array( 'status' => 502 ) );
			}
			return rest_ensure_response( array( 'message' => __( 'Sent. The test message should be there now.', 'erdo-draft-links' ) ) );
		}

		$email  = (string) wp_get_current_user()->user_email;
		$result = $this->notifications->test_email( $email );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: technical error message */
			return new WP_Error( 'erdo_mail_failed', sprintf( __( 'WordPress could not send the email: %s', 'erdo-draft-links' ), $result->get_error_message() ), array( 'status' => 502 ) );
		}
		return rest_ensure_response(
			array(
				/* translators: %s: email address */
				'message' => sprintf( __( 'Handed to your mail server for %s. If it isn’t there in a few minutes, check the spam folder; if it isn’t there either, your site needs an SMTP plugin.', 'erdo-draft-links' ), $email ),
			)
		);
	}
}
