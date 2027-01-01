<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional Monday email: what is waiting for you, what is waiting for your
 * reviewers and what was approved. Off until switched on in the settings,
 * and not sent to anyone who has nothing in it.
 */
class Erdo_Draft_Links_Summary {

	/** Monday (site time) of the last week handled, as Y-m-d. */
	const OPTION = 'erdo_draft_link_last_summary';
	const HOUR   = 8;
	const LIMIT  = 20;

	private Erdo_Draft_Links_DB $db;
	private Erdo_Draft_Links_Notifications $notifications;

	public function __construct( Erdo_Draft_Links_DB $db, Erdo_Draft_Links_Notifications $notifications ) {
		$this->db            = $db;
		$this->notifications = $notifications;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		// Runs on the hourly event rather than one of its own, so it follows
		// the site's timezone and still goes out when Monday's cron is late.
		$loader->add_action( Erdo_Draft_Links_Cron::EXPIRY_HOOK, $this, 'maybe_send', 20 );
	}

	public function maybe_send(): void {
		if ( ! Erdo_Draft_Links_Settings::get( 'weekly_summary' ) ) {
			// Switched on again later, it should wait for the next Monday.
			delete_option( self::OPTION );
			return;
		}

		$now    = current_datetime();
		$monday = $now->modify( 'monday this week' )->setTime( self::HOUR, 0 );
		$week   = $monday->format( 'Y-m-d' );
		$last   = (string) get_option( self::OPTION, '' );

		if ( '' === $last && $now->format( 'Y-m-d' ) !== $week ) {
			update_option( self::OPTION, $week, false );
			return;
		}
		if ( $last === $week || $now < $monday ) {
			return;
		}
		// Mark first: a mail failure must not turn into an hourly email loop.
		update_option( self::OPTION, $week, false );
		$this->send();
	}

	/**
	 * @return int Number of people written to.
	 */
	public function send(): int {
		$sent = 0;
		foreach ( $this->collect() as $email => $parts ) {
			$this->notifications->summary( (string) $email, $parts );
			++$sent;
		}
		return $sent;
	}

	/**
	 * @return array<string, array{feedback: array<int, int>, waiting: object[], approved: object[]}> Keyed by email address.
	 */
	public function collect(): array {
		$open     = $this->db->get_open_feedback_groups();
		$waiting  = $this->db->get_links_awaiting_review();
		$approved = $this->db->get_links_approved_since( time() - WEEK_IN_SECONDS );

		_prime_post_caches( array_unique( array_map( 'intval', array_merge( wp_list_pluck( $open, 'post_id' ), wp_list_pluck( $waiting, 'post_id' ), wp_list_pluck( $approved, 'post_id' ) ) ) ), false, false );
		$this->db->prime_links( wp_list_pluck( $open, 'link_id' ) );

		$people = array();
		$add    = function ( object $link ) use ( &$people ): array {
			$emails = $this->notifications->recipients( $link );
			foreach ( $emails as $email ) {
				$people[ $email ] ??= array(
					'feedback' => array(),
					'waiting'  => array(),
					'approved' => array(),
				);
			}
			return $emails;
		};

		foreach ( $open as $group ) {
			$post_id = (int) $group->post_id;
			if ( ! $this->is_current( $post_id ) ) {
				continue;
			}
			// The link may have been cleaned up; the post's author still cares.
			$link = (int) $group->link_id ? $this->db->get_link_by_id( (int) $group->link_id ) : null;
			$link = $link ?: (object) array(
				'id'         => 0,
				'post_id'    => $post_id,
				'created_by' => 0,
			);
			foreach ( $add( $link ) as $email ) {
				$people[ $email ]['feedback'][ $post_id ] = ( $people[ $email ]['feedback'][ $post_id ] ?? 0 ) + (int) $group->total;
			}
		}

		foreach ( $waiting as $link ) {
			$post_id = (int) $link->post_id;
			// Published since, so nobody is waiting for that review any more.
			if ( ! $this->is_current( $post_id ) || ( 'publish' === get_post_status( $post_id ) && ! Erdo_Draft_Links_Pending::is_pending( $link ) ) ) {
				continue;
			}
			foreach ( $add( $link ) as $email ) {
				// With open comments it's the team's turn, not the reviewer's.
				if ( ! isset( $people[ $email ]['feedback'][ $post_id ] ) ) {
					$people[ $email ]['waiting'][] = $link;
				}
			}
		}

		foreach ( $approved as $link ) {
			if ( $this->is_current( (int) $link->post_id ) ) {
				foreach ( $add( $link ) as $email ) {
					$people[ $email ]['approved'][] = $link;
				}
			}
		}

		return array_filter( $people, static fn( array $parts ): bool => (bool) array_filter( $parts ) );
	}

	private function is_current( int $post_id ): bool {
		$status = get_post_status( $post_id );
		return $status && 'trash' !== $status;
	}
}
