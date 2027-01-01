<?php
defined( 'ABSPATH' ) || exit;

/**
 * Emails sent about a draft link. Recipients are the people who care about
 * that specific link — whoever created it and the post's author — rather
 * than always the site admin, who is only the fallback.
 */
class Erdo_Draft_Links_Notifications {

	public function first_view( object $link ): void {
		$post_title = $this->title( (int) $link->post_id );

		$this->send(
			'first_view',
			$link,
			sprintf(
				/* translators: %s: post title */
				__( 'Your draft link was opened: %s', 'erdo-draft-links' ),
				$post_title
			),
			sprintf(
				/* translators: 1: link label, 2: post title, 3: admin URL to manage links */
				__( "The \"%1\$s\" draft link for \"%2\$s\" was just opened for the first time.\n\nManage links: %3\$s", 'erdo-draft-links' ),
				$this->label( $link ),
				$post_title,
				Erdo_Draft_Links_Admin_Pages::url( 'links' )
			)
		);
	}

	/**
	 * New comments, notes, suggestions and replies — one or several at once.
	 *
	 * @param object[] $rows Feedback rows, oldest first.
	 */
	public function feedback( object $link, array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		$post_title = $this->title( (int) $link->post_id );
		$count      = count( $rows );

		$this->send(
			'feedback',
			$link,
			1 === $count
				/* translators: %s: post title */
				? sprintf( __( 'New feedback on draft preview: %s', 'erdo-draft-links' ), $post_title )
				/* translators: 1: number of comments, 2: post title */
				: sprintf( _n( '%1$d new comment on draft preview: %2$s', '%1$d new comments on draft preview: %2$s', $count, 'erdo-draft-links' ), $count, $post_title ),
			$this->describe_rows( $rows ) . "\n\n" . sprintf(
				/* translators: %s: admin URL to manage feedback */
				__( 'Manage feedback: %s', 'erdo-draft-links' ),
				Erdo_Draft_Links_Admin_Pages::url( 'feedback', array( 'post_id' => (int) $link->post_id ) )
			)
		);
	}

	/**
	 * Plain-text list of feedback for emails.
	 *
	 * @param object[] $rows
	 */
	private function describe_rows( array $rows ): string {
		$parts = array();
		foreach ( $rows as $row ) {
			$quote = (string) ( $row->quote ?? '' );
			if ( (int) $row->parent_id > 0 ) {
				/* translators: %s: reviewer name */
				$head = sprintf( __( '%s replied:', 'erdo-draft-links' ), $row->author_name );
			} elseif ( '' !== (string) ( $row->suggestion ?? '' ) ) {
				/* translators: 1: reviewer name, 2: current text, 3: suggested text */
				$head = sprintf( __( '%1$s suggests changing “%2$s” to “%3$s”', 'erdo-draft-links' ), $row->author_name, $quote, $row->suggestion );
			} elseif ( '' !== $quote ) {
				/* translators: 1: reviewer name, 2: text on the page the note is about */
				$head = sprintf( __( '%1$s about “%2$s”:', 'erdo-draft-links' ), $row->author_name, $quote );
			} else {
				/* translators: %s: reviewer name */
				$head = sprintf( __( '%s wrote:', 'erdo-draft-links' ), $row->author_name );
			}
			$parts[] = trim( $head . "\n" . $row->message );
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * @param object[] $comments Comments left before the decision that weren't emailed yet.
	 */
	public function review( object $link, string $status, string $name, string $message, array $comments = array() ): void {
		$post_title = $this->title( (int) $link->post_id );
		$approved   = Erdo_Draft_Links_DB::REVIEW_APPROVED === $status;

		$subject = $approved
			/* translators: %s: post title */
			? sprintf( __( 'Draft approved: %s', 'erdo-draft-links' ), $post_title )
			/* translators: %s: post title */
			: sprintf( __( 'Changes requested: %s', 'erdo-draft-links' ), $post_title );

		$body = $approved
			/* translators: 1: reviewer name, 2: post title */
			? sprintf( __( '%1$s approved the draft "%2$s".', 'erdo-draft-links' ), $name, $post_title )
			/* translators: 1: reviewer name, 2: post title */
			: sprintf( __( '%1$s requested changes to the draft "%2$s".', 'erdo-draft-links' ), $name, $post_title );

		if ( '' !== $message ) {
			$body .= "\n\n" . $message;
		}
		if ( $comments ) {
			$body .= "\n\n" . __( 'Comments left with it:', 'erdo-draft-links' ) . "\n\n" . $this->describe_rows( $comments );
		}
		$edit_link = get_edit_post_link( (int) $link->post_id, 'raw' );
		if ( $edit_link ) {
			/* translators: %s: URL of the post editor */
			$body .= "\n\n" . sprintf( __( 'Open the post: %s', 'erdo-draft-links' ), $edit_link );
		}

		$this->send( 'review', $link, $subject, $body );
	}

	public function link_requested( object $link ): void {
		$post_title = $this->title( (int) $link->post_id );

		$this->send(
			'link_requested',
			$link,
			sprintf(
				/* translators: %s: post title */
				__( 'Someone asked for a new draft link: %s', 'erdo-draft-links' ),
				$post_title
			),
			sprintf(
				/* translators: 1: link label, 2: post title, 3: URL of the post editor */
				__( "Someone opened the \"%1\$s\" draft link for \"%2\$s\" after it stopped working, and asked for a new one.\n\nGenerate a new link from the post editor: %3\$s", 'erdo-draft-links' ),
				$this->label( $link ),
				$post_title,
				(string) get_edit_post_link( (int) $link->post_id, 'raw' )
			)
		);
	}

	public function expiring( object $link ): void {
		$post_title = $this->title( (int) $link->post_id );
		$expires    = strtotime( $link->expires_at . ' UTC' );

		$body = sprintf(
			/* translators: 1: link label, 2: post title, 3: time left, e.g. "23 hours", 4: date and time in the site's timezone */
			__( "The \"%1\$s\" draft link for \"%2\$s\" stops working in %3\$s (%4\$s).", 'erdo-draft-links' ),
			$this->label( $link ),
			$post_title,
			human_time_diff( time(), $expires ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires )
		);
		$body .= "\n\n" . ( Erdo_Draft_Links_DB::REVIEW_CHANGES === $link->review_status
			? __( 'The reviewer asked for changes and has not approved it yet.', 'erdo-draft-links' )
			: __( 'The draft has not been approved yet.', 'erdo-draft-links' ) );
		$body .= "\n\n" . sprintf(
			/* translators: %s: admin URL of the links screen */
			__( 'To give the reviewer more time, extend it here: %s', 'erdo-draft-links' ),
			Erdo_Draft_Links_Admin_Pages::url( 'links', array( 's' => rawurlencode( $post_title ) ) )
		);

		$this->send(
			'expiring',
			$link,
			sprintf(
				/* translators: %s: post title */
				__( 'Draft link expires soon: %s', 'erdo-draft-links' ),
				$post_title
			),
			$body
		);
	}

	/**
	 * Tells a reviewer who left their email that someone replied to them.
	 *
	 * @param string $email The reviewer's address.
	 * @param object $item  The top-level feedback item of the conversation.
	 * @param object $reply The reply row.
	 * @param string $url   Their review link, or '' if it no longer opens.
	 */
	public function reply_to_visitor( string $email, object $item, object $reply, string $url ): void {
		$post_title = $this->title( (int) $item->post_id );

		$body = sprintf(
			/* translators: 1: name of the person who replied, 2: post title, 3: reply text */
			__( "%1\$s replied to your feedback on \"%2\$s\":\n\n%3\$s", 'erdo-draft-links' ),
			(string) $reply->author_name,
			$post_title,
			(string) $reply->message
		);
		if ( '' !== $url ) {
			/* translators: %s: the reviewer's draft link */
			$body .= "\n\n" . sprintf( __( 'See the conversation: %s', 'erdo-draft-links' ), $url );
		}

		$this->mail_reviewer(
			$email,
			/* translators: %s: post title */
			sprintf( __( 'New reply about "%s"', 'erdo-draft-links' ), $post_title ),
			$body
		);
	}

	/**
	 * Sends a share link to a reviewer on behalf of an editor.
	 */
	public function invite( object $link, string $email, string $url, string $message, WP_User $sender ): bool {
		$post_title = $this->title( (int) $link->post_id );
		$parts      = array(
			'' !== $message
				? $message
				/* translators: 1: sender name, 2: post title */
				: sprintf( __( '%1$s would like your feedback on "%2$s".', 'erdo-draft-links' ), $sender->display_name, $post_title ),
			/* translators: %s: share link */
			sprintf( __( 'Open it here: %s', 'erdo-draft-links' ), $url ),
			$this->review_help( $link ),
		);

		return $this->mail_reviewer(
			$email,
			/* translators: %s: post title */
			sprintf( __( 'Please review: %s', 'erdo-draft-links' ), $post_title ),
			implode( "\n\n", $parts ),
			array( 'Reply-To: ' . str_replace( array( '"', ',', '<', '>', "\r", "\n" ), '', $sender->display_name ) . ' <' . $sender->user_email . '>' )
		);
	}

	public function remind_reviewer( object $link, string $url ): void {
		$post_title = $this->title( (int) $link->post_id );
		$this->mail_reviewer(
			(string) $link->invited_email,
			/* translators: %s: post title */
			sprintf( __( 'Reminder: please review %s', 'erdo-draft-links' ), $post_title ),
			implode(
				"\n\n",
				array(
					/* translators: %s: post title */
					sprintf( __( '"%s" is still waiting for your feedback.', 'erdo-draft-links' ), $post_title ),
					/* translators: %s: share link */
					sprintf( __( 'Open it here: %s', 'erdo-draft-links' ), $url ),
					$this->review_help( $link ),
				)
			)
		);
	}

	/**
	 * Reviewers don't know what "WordPress" is, so unless the site or an SMTP
	 * plugin already sets a sender name, they see the site's name.
	 *
	 * @param string[] $headers
	 */
	private function mail_reviewer( string $to, string $subject, string $body, array $headers = array() ): bool {
		$from_name = static function ( $name ) {
			$site = trim( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );
			return 'WordPress' === $name && '' !== $site ? $site : $name;
		};
		// Early, so anything else that sets the name has the last word.
		add_filter( 'wp_mail_from_name', $from_name, 1 );
		$sent = wp_mail( $to, $subject, $body, $headers );
		remove_filter( 'wp_mail_from_name', $from_name, 1 );
		return $sent;
	}

	/**
	 * The weekly summary for one person.
	 *
	 * @param array{feedback: array<int, int>, waiting: object[], approved: object[]} $parts
	 */
	public function summary( string $email, array $parts ): void {
		$sections = array();

		if ( $parts['feedback'] ) {
			$lines = array();
			foreach ( array_slice( $parts['feedback'], 0, Erdo_Draft_Links_Summary::LIMIT, true ) as $post_id => $total ) {
				/* translators: 1: post title, 2: number of comments */
				$lines[] = '- ' . sprintf( _n( '%1$s: %2$d open comment', '%1$s: %2$d open comments', $total, 'erdo-draft-links' ), $this->title( $post_id ), $total )
					. "\n  " . Erdo_Draft_Links_Admin_Pages::url( 'feedback', array( 'post_id' => $post_id ) );
			}
			$sections[] = $this->section( __( 'Waiting for you', 'erdo-draft-links' ), $lines, count( $parts['feedback'] ) );
		}

		if ( $parts['waiting'] ) {
			$lines = array();
			foreach ( array_slice( $parts['waiting'], 0, Erdo_Draft_Links_Summary::LIMIT ) as $link ) {
				$lines[] = '- ' . $this->title( (int) $link->post_id ) . ' (' . $this->label( $link ) . '): ' . (
					$link->last_viewed_at
						/* translators: %s: time, e.g. "3 days" */
						? sprintf( __( 'last opened %s ago', 'erdo-draft-links' ), human_time_diff( (int) strtotime( $link->last_viewed_at . ' UTC' ) ) )
						: __( 'not opened yet', 'erdo-draft-links' )
				);
			}
			$sections[] = $this->section( __( 'Waiting for the reviewer', 'erdo-draft-links' ), $lines, count( $parts['waiting'] ) );
		}

		if ( $parts['approved'] ) {
			$lines = array();
			foreach ( array_slice( $parts['approved'], 0, Erdo_Draft_Links_Summary::LIMIT ) as $link ) {
				/* translators: 1: post title, 2: reviewer name */
				$lines[] = '- ' . sprintf( __( '%1$s, by %2$s', 'erdo-draft-links' ), $this->title( (int) $link->post_id ), $link->reviewer_name );
			}
			$sections[] = $this->section( __( 'Approved in the last 7 days', 'erdo-draft-links' ), $lines, count( $parts['approved'] ) );
		}

		/* translators: %s: URL of the links screen */
		$sections[] = sprintf( __( 'All links: %s', 'erdo-draft-links' ), Erdo_Draft_Links_Admin_Pages::url( 'links' ) )
			. "\n" . __( 'You get this on Mondays when something is open. An administrator can switch it off under Draft Links → Settings.', 'erdo-draft-links' );

		wp_mail(
			$email,
			/* translators: %s: site name */
			sprintf( __( 'Your draft reviews this week: %s', 'erdo-draft-links' ), wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) ),
			implode( "\n\n", $sections )
		);
	}

	/**
	 * @param string[] $lines Already limited to what fits in an email.
	 */
	private function section( string $heading, array $lines, int $total ): string {
		$more = $total - count( $lines );
		if ( $more > 0 ) {
			/* translators: %d: number of posts not listed */
			$lines[] = '- ' . sprintf( _n( 'and %d more', 'and %d more', $more, 'erdo-draft-links' ), $more );
		}
		return $heading . "\n" . implode( "\n", $lines );
	}

	/**
	 * @return true|WP_Error
	 */
	public function test_email( string $email ) {
		$error   = null;
		$capture = static function ( $failure ) use ( &$error ): void {
			$error = $failure;
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = wp_mail(
			$email,
			__( 'Draft Links test email', 'erdo-draft-links' ),
			__( 'It works: your site can send Draft Links notifications to this address.', 'erdo-draft-links' )
		);
		remove_action( 'wp_mail_failed', $capture );

		if ( $sent ) {
			return true;
		}
		return is_wp_error( $error ) ? $error : new WP_Error( 'erdo_mail_failed', __( 'unknown error', 'erdo-draft-links' ) );
	}

	/**
	 * @return int|WP_Error HTTP status code.
	 */
	public function test_webhook( string $url ) {
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'text'  => __( 'It works: Draft Links notifications will show up here.', 'erdo-draft-links' ),
						'event' => 'test',
					)
				),
			)
		);
		return is_wp_error( $response ) ? $response : (int) wp_remote_retrieve_response_code( $response );
	}

	private function review_help( object $link ): string {
		$help = __( 'You don’t need an account. Use the bar at the bottom of the page to comment, point at something on the page, and approve or request changes.', 'erdo-draft-links' );
		if ( $link->expires_at ) {
			/* translators: %s: date and time */
			$help .= ' ' . sprintf( __( 'The link works until %s.', 'erdo-draft-links' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $link->expires_at . ' UTC' ) ) );
		}
		if ( '' !== (string) $link->password_hash ) {
			$help .= ' ' . __( 'You will be asked for a password, which you get separately.', 'erdo-draft-links' );
		}
		return $help;
	}

	/**
	 * @return string[]
	 */
	public function recipients( object $link ): array {
		$emails = array();

		foreach ( array( (int) ( $link->created_by ?? 0 ), (int) get_post_field( 'post_author', (int) $link->post_id ) ) as $user_id ) {
			$user = $user_id ? get_userdata( $user_id ) : false;
			if ( $user && is_email( $user->user_email ) ) {
				$emails[] = $user->user_email;
			}
		}

		if ( ! $emails ) {
			$emails[] = (string) get_option( 'admin_email' );
		}
		$emails = array_merge( $emails, Erdo_Draft_Links_Settings::extra_recipients() );

		/**
		 * Filters who receives emails about a draft link.
		 *
		 * @param string[] $emails Email addresses.
		 * @param object   $link   The link row.
		 */
		return array_values( array_unique( array_filter( (array) apply_filters( 'erdo_draft_links_notification_recipients', $emails, $link ), 'is_email' ) ) );
	}

	/**
	 * @param string $event One of Erdo_Draft_Links_Settings::EVENTS; skipped when switched off.
	 */
	private function send( string $event, object $link, string $subject, string $body ): void {
		if ( ! Erdo_Draft_Links_Settings::notify_enabled( $event ) ) {
			return;
		}
		$to = $this->recipients( $link );
		if ( $to ) {
			wp_mail( $to, $subject, $body );
		}
		$this->post_to_webhook( $event, $link, $subject, $body );
	}

	/**
	 * Slack incoming webhooks and most automation tools accept this format.
	 */
	private function post_to_webhook( string $event, object $link, string $subject, string $body ): void {
		$url = (string) Erdo_Draft_Links_Settings::get( 'webhook_url' );
		if ( '' === $url ) {
			return;
		}
		$escape = static fn( string $text ): string => str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );

		/**
		 * Filters the JSON body sent to the webhook.
		 *
		 * @param array  $payload `text` is what Slack shows.
		 * @param string $event   One of Erdo_Draft_Links_Settings::EVENTS.
		 * @param object $link    The link row.
		 */
		$payload = (array) apply_filters(
			'erdo_draft_links_webhook_payload',
			array(
				'text'    => '*' . $escape( $subject ) . "*\n" . $escape( $body ),
				'event'   => $event,
				'post_id' => (int) $link->post_id,
				'link_id' => (int) $link->id,
			),
			$event,
			$link
		);

		// Only public addresses (wp_safe_remote_post), and never hold up the reviewer's request.
		wp_safe_remote_post(
			$url,
			array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => wp_json_encode( $payload ),
			)
		);
	}

	/**
	 * The title as typed. get_the_title() is meant for HTML: it would put
	 * "&#8217;" and a "Private:" prefix into plain-text subjects.
	 */
	private function title( int $post_id ): string {
		$post  = get_post( $post_id );
		$title = $post ? trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
		return '' !== $title ? $title : __( '(no title)', 'erdo-draft-links' );
	}

	private function label( object $link ): string {
		return '' !== (string) $link->label ? (string) $link->label : __( 'Untitled link', 'erdo-draft-links' );
	}
}
