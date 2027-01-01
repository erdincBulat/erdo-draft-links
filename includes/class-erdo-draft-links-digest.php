<?php
defined( 'ABSPATH' ) || exit;

/**
 * Turns a burst of comments into one email. New feedback waits until the
 * reviewer has been quiet for a few minutes; what was already sent is
 * tracked per row (`notified_at`), so nothing is sent twice or lost when
 * WP-Cron runs late.
 */
class Erdo_Draft_Links_Digest {

	const HOOK     = 'erdo_draft_link_send_digest';
	const QUIET    = 5 * MINUTE_IN_SECONDS;
	const MAX_WAIT = 30 * MINUTE_IN_SECONDS;

	private Erdo_Draft_Links_DB $db;
	private Erdo_Draft_Links_Notifications $notifications;

	public function __construct( Erdo_Draft_Links_DB $db, Erdo_Draft_Links_Notifications $notifications ) {
		$this->db            = $db;
		$this->notifications = $notifications;
	}

	public function register( Erdo_Draft_Links_Loader $loader ): void {
		$loader->add_action( self::HOOK, $this, 'run', 10, 1 );
	}

	/**
	 * Call after storing feedback from a reviewer.
	 */
	public function queue( int $link_id ): void {
		if ( ! Erdo_Draft_Links_Settings::get( 'notify_bundle' ) ) {
			$this->deliver( $link_id );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( $link_id ) ) ) {
			wp_schedule_single_event( time() + self::QUIET, self::HOOK, array( $link_id ) );
		}
	}

	/**
	 * @param int $link_id
	 */
	public function run( $link_id ): void {
		$link_id = (int) $link_id;
		$rows    = $this->db->get_unnotified_feedback( $link_id );
		if ( ! $rows ) {
			return;
		}

		$oldest = strtotime( $rows[0]->created_at . ' UTC' );
		$newest = strtotime( end( $rows )->created_at . ' UTC' );
		// Still writing: wait for them to finish, but not forever.
		if ( time() - $newest < self::QUIET - 30 && time() - $oldest < self::MAX_WAIT ) {
			wp_schedule_single_event( $newest + self::QUIET, self::HOOK, array( $link_id ) );
			return;
		}
		$this->deliver( $link_id );
	}

	/**
	 * Safety net for sites where a single event got lost (hourly).
	 */
	public function flush_overdue(): void {
		foreach ( $this->db->get_links_awaiting_digest( self::MAX_WAIT + self::QUIET ) as $link_id ) {
			$this->deliver( $link_id );
		}
	}

	/**
	 * Feedback that hasn't been emailed yet, marked as sent: the caller puts
	 * it in an email of its own (a decision carries the comments before it).
	 *
	 * @return object[]
	 */
	public function take( int $link_id ): array {
		$rows = $this->db->get_unnotified_feedback( $link_id );
		// Mark first: a mail failure must not turn into an email loop.
		$this->db->mark_notified( wp_list_pluck( $rows, 'id' ) );
		wp_clear_scheduled_hook( self::HOOK, array( $link_id ) );
		return $rows;
	}

	private function deliver( int $link_id ): void {
		$rows = $this->take( $link_id );
		$link = $rows ? $this->db->get_link_by_id( $link_id ) : null;
		if ( $link && get_post( (int) $link->post_id ) ) {
			$this->notifications->feedback( $link, $rows );
		}
	}
}
