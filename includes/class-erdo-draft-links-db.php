<?php
defined( 'ABSPATH' ) || exit;

class Erdo_Draft_Links_DB {

	const FEEDBACK_STATUS_OPEN = 'in_progress';
	const FEEDBACK_STATUS_DONE = 'completed';

	const REVIEW_PENDING   = 'pending';
	const REVIEW_APPROVED  = 'approved';
	const REVIEW_CHANGES   = 'changes_requested';

	const FEEDBACK_TYPE_COMMENT    = 'comment';
	const FEEDBACK_TYPE_ANNOTATION = 'annotation';
	const FEEDBACK_TYPE_APPROVAL   = 'approval';
	const FEEDBACK_TYPE_CHANGES    = 'changes_requested';
	const FEEDBACK_TYPE_SUGGESTION = 'suggestion';
	/** A note by the team for the team; reviewers never see it. */
	const FEEDBACK_TYPE_INTERNAL   = 'internal';

	/** What counts as "open feedback", as a fixed SQL list. */
	const OPEN_TYPES_SQL = "'comment', 'annotation', 'changes_requested', 'suggestion'";

	/** Link sources: the post as saved, or the changes not published yet. */
	const SOURCE_LIVE    = '';
	const SOURCE_PENDING = 'pending';

	/** Results of record_view(). */
	const VIEW_DENIED  = 0;
	const VIEW_FIRST   = 1;
	const VIEW_COUNTED = 2;

	const CACHE_GROUP = 'erdo_draft_link';

	private static ?Erdo_Draft_Links_DB $instance = null;
	private string $table;
	private string $feedback_table;

	private function __construct() {
		global $wpdb;
		$this->table          = $wpdb->prefix . 'erdo_draft_links';
		$this->feedback_table = $wpdb->prefix . 'erdo_draft_feedback';
	}

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function activate(): void {
		// Routes through the same version-gated path as the normal plugins_loaded
		// check, so a reactivation after a manual file update (not a WP-managed
		// auto-update, which never re-fires this hook) still runs the migrations
		// instead of silently skipping them.
		$db = self::get_instance();
		( new Erdo_Draft_Links_Migrator( $db, new Erdo_Draft_Links_Token() ) )->maybe_upgrade();
	}

	public static function deactivate(): void {
		// Table is kept on deactivation; removed only on uninstall.
	}

	/**
	 * Current schema. dbDelta() adds missing columns/indexes; anything it
	 * can't do lives in Erdo_Draft_Links_Migrator. All datetimes are GMT.
	 */
	public function create_tables(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$table   = $this->table;

		$sql_links = "CREATE TABLE $table (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  post_id bigint(20) UNSIGNED NOT NULL,
  label varchar(100) NOT NULL DEFAULT '',
  token_hash varchar(255) NOT NULL,
  token_enc varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  expires_at datetime DEFAULT NULL,
  last_viewed_at datetime DEFAULT NULL,
  view_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  max_views int(10) UNSIGNED DEFAULT NULL,
  password_hash varchar(255) NOT NULL DEFAULT '',
  is_active tinyint(1) NOT NULL DEFAULT 1,
  review_status varchar(20) NOT NULL DEFAULT 'pending',
  reviewed_at datetime DEFAULT NULL,
  reviewer_name varchar(100) NOT NULL DEFAULT '',
  reviewed_modified datetime DEFAULT NULL,
  expiry_notified_at datetime DEFAULT NULL,
  source varchar(10) NOT NULL DEFAULT '',
  invited_email varchar(100) NOT NULL DEFAULT '',
  invited_at datetime DEFAULT NULL,
  remind tinyint(1) NOT NULL DEFAULT 0,
  reminded_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY post_id (post_id),
  KEY token_hash (token_hash(64)),
  KEY is_active (is_active)
) $charset;";

		$feedback_table = $this->feedback_table;

		$sql_feedback = "CREATE TABLE $feedback_table (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  post_id bigint(20) UNSIGNED NOT NULL,
  link_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  parent_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  type varchar(20) NOT NULL DEFAULT 'comment',
  author_name varchar(100) NOT NULL DEFAULT '',
  author_email varchar(100) NOT NULL DEFAULT '',
  message text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'in_progress',
  reply text DEFAULT NULL,
  replied_at datetime DEFAULT NULL,
  selector text DEFAULT NULL,
  x_percent decimal(7,4) DEFAULT NULL,
  y_percent decimal(7,4) DEFAULT NULL,
  viewport varchar(20) NOT NULL DEFAULT '',
  client_info varchar(100) NOT NULL DEFAULT '',
  quote text DEFAULT NULL,
  suggestion text DEFAULT NULL,
  outcome varchar(20) NOT NULL DEFAULT '',
  is_internal tinyint(1) NOT NULL DEFAULT 0,
  notified_at datetime DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY post_id (post_id),
  KEY link_id (link_id),
  KEY parent_id (parent_id),
  KEY status_type (status, type)
) $charset;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_links );
		dbDelta( $sql_feedback );
	}

	// -------------------------------------------------------------------------
	// Links
	// -------------------------------------------------------------------------

	/**
	 * @param array{post_id: int, token_hash: string, token_enc: string, label?: string, expires_at?: ?string, created_by?: int, password_hash?: string, max_views?: ?int} $data
	 */
	public function insert_link( array $data ): int|false {
		global $wpdb;

		$post_id = (int) $data['post_id'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert(
			$this->table,
			array(
				'post_id'       => $post_id,
				'label'         => (string) ( $data['label'] ?? '' ),
				'token_hash'    => (string) $data['token_hash'],
				'token_enc'     => (string) $data['token_enc'],
				'created_by'    => (int) ( $data['created_by'] ?? 0 ),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'    => $data['expires_at'] ?? null,
				'view_count'    => 0,
				'max_views'     => isset( $data['max_views'] ) && $data['max_views'] > 0 ? (int) $data['max_views'] : null,
				'password_hash' => (string) ( $data['password_hash'] ?? '' ),
				'is_active'     => 1,
				'review_status' => self::REVIEW_PENDING,
				'source'        => self::SOURCE_PENDING === ( $data['source'] ?? '' ) ? self::SOURCE_PENDING : self::SOURCE_LIVE,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
		);

		wp_cache_delete( "erdo_draft_link_post_{$post_id}", 'erdo_draft_link' );

		return $result ? (int) $wpdb->insert_id : false;
	}

	public function get_active_links_by_post( int $post_id ): array {
		global $wpdb;

		$cache_key = "erdo_draft_link_post_{$post_id}";
		$cached    = wp_cache_get( $cache_key, 'erdo_draft_link' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE post_id = %d AND is_active = 1 AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY created_at DESC, id DESC",
				$post_id,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows = $rows ?: array();

		// Short TTL: the expiry filter above is evaluated at query time.
		wp_cache_set( $cache_key, $rows, 'erdo_draft_link', MINUTE_IN_SECONDS );

		return $rows;
	}

	/**
	 * Looks a link up by the HMAC of its raw token, regardless of status, so the
	 * caller can tell "revoked"/"expired" apart from "unknown".
	 */
	public function get_link_by_token_hash( string $token_hash ): ?object {
		global $wpdb;

		$cache_key = "erdo_draft_link_hash_{$token_hash}";
		$cached    = wp_cache_get( $cache_key, 'erdo_draft_link' );
		if ( false !== $cached ) {
			return $cached ?: null;
		}

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE token_hash = %s LIMIT 1", $token_hash )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_set( $cache_key, $row ?: '', 'erdo_draft_link', 300 );

		return $row ?: null;
	}

	public function get_link_by_id( int $id ): ?object {
		global $wpdb;

		$cache_key = "erdo_draft_link_id_{$id}";
		$cached    = wp_cache_get( $cache_key, 'erdo_draft_link' );
		if ( false !== $cached ) {
			return $cached ?: null;
		}

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_set( $cache_key, $row ?: '', 'erdo_draft_link', 300 );

		return $row ?: null;
	}

	/**
	 * Counts one open of a link. The checks happen inside the UPDATE, so they
	 * hold even when several people open the link at the same moment.
	 *
	 * @return int VIEW_FIRST for the very first open, VIEW_COUNTED for later
	 *             ones, VIEW_DENIED if the link was turned off or its open
	 *             limit was reached in the meantime.
	 */
	public function record_view( object $link ): int {
		global $wpdb;

		$table  = esc_sql( $this->table );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$result = self::VIEW_DENIED;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 0 === (int) $link->view_count && 1 === (int) $wpdb->query(
			$wpdb->prepare( "UPDATE `{$table}` SET view_count = 1, last_viewed_at = %s WHERE id = %d AND is_active = 1 AND view_count = 0", $now, (int) $link->id )
		) ) {
			$result = self::VIEW_FIRST;
		} elseif ( 1 === (int) $wpdb->query(
			$wpdb->prepare( "UPDATE `{$table}` SET view_count = view_count + 1, last_viewed_at = %s WHERE id = %d AND is_active = 1 AND ( max_views IS NULL OR view_count < max_views )", $now, (int) $link->id )
		) ) {
			$result = self::VIEW_COUNTED;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->flush_link_cache( $link );

		return $result;
	}

	/**
	 * Updates editable fields of a link. Pass only the keys to change.
	 *
	 * @param array{label?: string, expires_at?: ?string, max_views?: ?int, password_hash?: string, is_active?: int, review_status?: string, invited_email?: string, invited_at?: ?string, remind?: int, reminded_at?: ?string} $fields
	 */
	public function update_link( int $link_id, array $fields ): bool {
		$formats = array(
			'label'         => '%s',
			'expires_at'    => '%s',
			'max_views'     => '%d',
			'password_hash' => '%s',
			'is_active'     => '%d',
			'review_status' => '%s',
			'invited_email' => '%s',
			'invited_at'    => '%s',
			'remind'        => '%d',
			'reminded_at'   => '%s',
		);
		$fields  = array_intersect_key( $fields, $formats );
		if ( ! $fields ) {
			return false;
		}
		// A new expiry gets its own "expires soon" email.
		if ( array_key_exists( 'expires_at', $fields ) ) {
			$fields['expiry_notified_at'] = null;
			$formats['expiry_notified_at'] = '%s';
		}

		global $wpdb;

		$link = $this->get_link_by_id( $link_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update( $this->table, $fields, array( 'id' => $link_id ), array_values( array_merge( $fields, array_intersect_key( $formats, $fields ) ) ), array( '%d' ) );

		if ( $link ) {
			$this->flush_link_cache( $link );
		}

		return false !== $result;
	}

	public function revoke_link_by_id( int $link_id ): bool {
		global $wpdb;

		$link = $this->get_link_by_id( $link_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->table,
			array( 'is_active' => 0 ),
			array( 'id' => $link_id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( $link ) {
			$this->flush_link_cache( $link );
		}

		return false !== $result;
	}

	/**
	 * Stores a reviewer's decision on the link, together with the post's
	 * modification time at that moment so later edits can mark it as stale.
	 */
	public function record_review( int $link_id, string $status, string $reviewer_name, string $post_modified_gmt ): bool {
		if ( ! in_array( $status, array( self::REVIEW_APPROVED, self::REVIEW_CHANGES, self::REVIEW_PENDING ), true ) ) {
			return false;
		}

		global $wpdb;

		$link = $this->get_link_by_id( $link_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->table,
			array(
				'review_status'     => $status,
				'reviewed_at'       => gmdate( 'Y-m-d H:i:s' ),
				'reviewer_name'     => $reviewer_name,
				'reviewed_modified' => $post_modified_gmt,
			),
			array( 'id' => $link_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( $link ) {
			$this->flush_link_cache( $link );
		}

		return false !== $result;
	}

	public function delete_link_by_id( int $id ): void {
		global $wpdb;

		$link = $this->get_link_by_id( $id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->table, array( 'id' => $id ), array( '%d' ) );

		if ( $link ) {
			$this->flush_link_cache( $link );
		}
	}

	public function delete_by_post( int $post_id ): void {
		global $wpdb;

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$links = $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, token_hash FROM `{$table}` WHERE post_id = %d", $post_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$this->table,
			array( 'post_id' => $post_id ),
			array( '%d' )
		);

		foreach ( (array) $links as $link ) {
			$this->flush_link_cache( $link );
		}
		wp_cache_delete( "erdo_draft_link_post_{$post_id}", 'erdo_draft_link' );
	}

	/**
	 * Every cache key a link row can be reached by. Any write to a link must
	 * call this, or a revoked/deleted link stays usable until the TTL runs out.
	 */
	private function flush_link_cache( object $link ): void {
		wp_cache_delete( "erdo_draft_link_id_{$link->id}", 'erdo_draft_link' );
		wp_cache_delete( "erdo_draft_link_post_{$link->post_id}", 'erdo_draft_link' );
		wp_cache_delete( "erdo_draft_link_hash_{$link->token_hash}", 'erdo_draft_link' );
	}

	/**
	 * Loads what the Posts/Pages lists show per row (active links and open
	 * comments) in two queries instead of two per row.
	 *
	 * @param int[] $post_ids
	 */
	public function prime_posts( array $post_ids ): void {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( ! $post_ids ) {
			return;
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$links        = esc_sql( $this->table );
		$feedback     = esc_sql( $this->feedback_table );
		$open_types   = self::OPEN_TYPES_SQL;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$links}` WHERE post_id IN ( {$placeholders} ) AND is_active = 1 AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY created_at DESC, id DESC",
				array_merge( $post_ids, array( gmdate( 'Y-m-d H:i:s' ) ) )
			)
		);
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, COUNT(*) AS n FROM `{$feedback}` WHERE post_id IN ( {$placeholders} ) AND parent_id = 0 AND type IN ( {$open_types} ) AND status = %s GROUP BY post_id",
				array_merge( $post_ids, array( self::FEEDBACK_STATUS_OPEN ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$by_post = array_fill_keys( $post_ids, array() );
		foreach ( (array) $rows as $row ) {
			$by_post[ (int) $row->post_id ][] = $row;
		}
		$open = array_fill_keys( $post_ids, 0 );
		foreach ( (array) $counts as $count ) {
			$open[ (int) $count->post_id ] = (int) $count->n;
		}
		foreach ( $post_ids as $post_id ) {
			wp_cache_set( "erdo_draft_link_post_{$post_id}", $by_post[ $post_id ], self::CACHE_GROUP, MINUTE_IN_SECONDS );
			wp_cache_set( $this->count_key( 'open_' . $post_id ), $open[ $post_id ], self::CACHE_GROUP, self::COUNT_TTL );
		}
	}

	/**
	 * Loads several links into the cache get_link_by_id() reads from.
	 *
	 * @param int[] $ids
	 */
	public function prime_links( array $ids ): void {
		$ids = array_values(
			array_filter(
				array_unique( array_map( 'intval', $ids ) ),
				static fn( $id ) => $id > 0 && false === wp_cache_get( "erdo_draft_link_id_{$id}", self::CACHE_GROUP )
			)
		);
		if ( ! $ids ) {
			return;
		}

		global $wpdb;

		$table        = esc_sql( $this->table );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id IN ( {$placeholders} )", $ids ), OBJECT_K );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( $ids as $id ) {
			wp_cache_set( "erdo_draft_link_id_{$id}", $rows[ $id ] ?? '', self::CACHE_GROUP, 300 );
		}
	}

	// -------------------------------------------------------------------------
	// Cached feedback counts. Every key contains the group's "last changed"
	// stamp, which any feedback write renews — so a count is never stale after
	// a comment, reply, status change or deletion.
	// -------------------------------------------------------------------------

	const COUNT_TTL = 5 * MINUTE_IN_SECONDS;

	private function count_key( string $what ): string {
		return 'fb_' . md5( $what . '|' . wp_cache_get_last_changed( self::CACHE_GROUP ) );
	}

	private function feedback_changed(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	public function get_table_name(): string {
		return $this->table;
	}

	public function get_feedback_table_name(): string {
		return $this->feedback_table;
	}

	// -------------------------------------------------------------------------
	// Admin list methods
	//
	// $query keys (all optional):
	//   status    'all' | 'active' | 'expired' | 'revoked'
	//   author_id > 0 limits results to posts written by that user — used for
	//             users who can't edit others' posts, so they only see their own.
	//   search    matched against the link label and the post title.
	//   orderby   'id' | 'created_at' | 'expires_at' | 'view_count' | 'last_viewed_at'
	//   order     'asc' | 'desc'
	// -------------------------------------------------------------------------

	const LINK_ORDERBY = array( 'id', 'created_at', 'expires_at', 'view_count', 'last_viewed_at' );

	public function get_links_paginated( int $page, int $per_page, array $query = array() ): array {
		global $wpdb;

		$table = esc_sql( $this->table );
		list( $where, $args ) = $this->links_where( $query );

		$orderby = in_array( $query['orderby'] ?? '', self::LINK_ORDERBY, true ) ? $query['orderby'] : 'id';
		$order   = 'asc' === strtolower( (string) ( $query['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;

		// $where is built only from fixed SQL and placeholders (links_where/feedback_where); its values are in $args.
		// $orderby/$order come from the whitelist above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE {$where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d", $args ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $rows ?: array();
	}

	/**
	 * Number of links per view of the Links screen, in one query.
	 *
	 * @return array{all: int, active: int, expired: int, revoked: int}
	 */
	public function get_links_status_counts( int $author_id = 0 ): array {
		global $wpdb;

		$table = esc_sql( $this->table );
		$now   = gmdate( 'Y-m-d H:i:s' );
		list( $where, $args ) = $this->links_where( array( 'author_id' => $author_id ) );

		// $where is built only from fixed SQL and placeholders; its values are in $args.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, SUM( CASE WHEN is_active = 0 THEN 1 ELSE 0 END ) AS revoked, SUM( CASE WHEN is_active = 1 AND expires_at IS NOT NULL AND expires_at <= %s THEN 1 ELSE 0 END ) AS expired FROM `{$table}` WHERE {$where}",
				array_merge( array( $now ), $args )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$total   = (int) ( $row->total ?? 0 );
		$revoked = (int) ( $row->revoked ?? 0 );
		$expired = (int) ( $row->expired ?? 0 );

		return array(
			'all'     => $total,
			'active'  => $total - $revoked - $expired,
			'expired' => $expired,
			'revoked' => $revoked,
		);
	}

	public function get_links_count( array $query = array() ): int {
		global $wpdb;

		$table = esc_sql( $this->table );
		list( $where, $args ) = $this->links_where( $query );
		$sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return (int) $count;
	}

	/**
	 * @return array{0: string, 1: array} WHERE clause with placeholders, and its arguments.
	 */
	private function links_where( array $query ): array {
		global $wpdb;

		$where = array( '1=1' );
		$args  = array();

		switch ( $query['status'] ?? 'all' ) {
			case 'active':
				$where[] = 'is_active = 1 AND ( expires_at IS NULL OR expires_at > %s )';
				$args[]  = gmdate( 'Y-m-d H:i:s' );
				break;
			case 'expired':
				$where[] = 'is_active = 1 AND expires_at IS NOT NULL AND expires_at <= %s';
				$args[]  = gmdate( 'Y-m-d H:i:s' );
				break;
			case 'revoked':
				$where[] = 'is_active = 0';
				break;
		}

		$author_id = (int) ( $query['author_id'] ?? 0 );
		if ( $author_id > 0 ) {
			$where[] = "post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_author = %d )";
			$args[]  = $author_id;
		}

		$search = trim( (string) ( $query['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = "( label LIKE %s OR post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s ) )";
			$args[]  = $like;
			$args[]  = $like;
		}

		return array( implode( ' AND ', $where ), $args );
	}

	// -------------------------------------------------------------------------
	// Preview feedback (own table — not stored as WordPress comments)
	// -------------------------------------------------------------------------

	/**
	 * @param array{type?: string, author_email?: string, parent_id?: int, user_id?: int, selector?: string, x_percent?: float, y_percent?: float, viewport?: string} $extra
	 */
	public function add_feedback( int $post_id, int $link_id, string $name, string $message, array $extra = array() ): int {
		global $wpdb;

		$row = array(
			'post_id'      => $post_id,
			'link_id'      => $link_id,
			'parent_id'    => (int) ( $extra['parent_id'] ?? 0 ),
			'user_id'      => (int) ( $extra['user_id'] ?? 0 ),
			'type'         => (string) ( $extra['type'] ?? self::FEEDBACK_TYPE_COMMENT ),
			'author_name'  => $name,
			'author_email' => (string) ( $extra['author_email'] ?? '' ),
			'message'      => $message,
			'status'       => self::FEEDBACK_STATUS_OPEN,
			'viewport'     => (string) ( $extra['viewport'] ?? '' ),
			'client_info'  => (string) ( $extra['client_info'] ?? '' ),
			'is_internal'  => empty( $extra['is_internal'] ) ? 0 : 1,
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' );

		// Position, quoted text and suggestion — left NULL for plain comments.
		foreach ( array( 'selector' => '%s', 'x_percent' => '%f', 'y_percent' => '%f', 'quote' => '%s', 'suggestion' => '%s' ) as $key => $format ) {
			if ( isset( $extra[ $key ] ) ) {
				$row[ $key ] = $extra[ $key ];
				$formats[]   = $format;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert( $this->feedback_table, $row, $formats );
		$this->feedback_changed();

		return $result ? (int) $wpdb->insert_id : 0;
	}

	public function get_feedback_by_id( int $id ): ?object {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ?: null;
	}

	/**
	 * Feedback left through one specific link — what a preview visitor may see.
	 * Feedback from other links on the same post (other clients) stays private.
	 */
	public function get_feedback_by_link( int $link_id, int $limit = 50 ): array {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE link_id = %d AND parent_id = 0 AND is_internal = 0 ORDER BY id DESC LIMIT %d", $link_id, $limit ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows ?: array();
	}

	public function update_feedback_status( int $id, string $status ): bool {
		if ( ! in_array( $status, array( self::FEEDBACK_STATUS_OPEN, self::FEEDBACK_STATUS_DONE ), true ) ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->feedback_table,
			array( 'status' => $status ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		$this->feedback_changed();

		return false !== $result;
	}

	/**
	 * Feedback rows (top-level and replies) left with this email, oldest first.
	 *
	 * @return object[]
	 */
	public function get_feedback_by_email( string $email, int $limit, int $offset = 0 ): array {
		global $wpdb;

		if ( '' === trim( $email ) ) {
			return array();
		}
		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE author_email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, $limit, $offset )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}

	/**
	 * Removes what identifies the person behind a feedback row; the text stays.
	 */
	public function anonymize_feedback( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->feedback_table,
			array(
				'author_name'  => __( 'Anonymous', 'erdo-draft-links' ),
				'author_email' => '',
				'client_info'  => '',
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Forgets an address links were emailed to.
	 *
	 * @return int Number of links it was removed from.
	 */
	public function erase_invited_email( string $email ): int {
		global $wpdb;

		$table = esc_sql( $this->table );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE invited_email = %s", $email ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $ids as $id ) {
			$this->update_link( (int) $id, array( 'invited_email' => '', 'remind' => 0 ) );
		}
		return count( $ids );
	}

	/**
	 * Adds a reply (a child row) to a top-level feedback item. Staff replies
	 * carry the WordPress user id; visitor replies have user_id 0 and the
	 * email address the visitor left with it, if any.
	 */
	public function add_reply( object $parent, int $user_id, string $name, string $message, string $email = '', bool $is_internal = false ): int {
		return $this->add_feedback(
			(int) $parent->post_id,
			(int) $parent->link_id,
			$name,
			$message,
			array(
				'parent_id'    => (int) $parent->id,
				'user_id'      => $user_id,
				'author_email' => $email,
				'is_internal'  => $is_internal || (int) $parent->is_internal,
			)
		);
	}

	/**
	 * Records what happened to a text suggestion ('accepted' or 'declined')
	 * and resolves it; '' reopens it.
	 */
	public function set_suggestion_outcome( int $id, string $outcome ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->feedback_table,
			array(
				'outcome' => $outcome,
				'status'  => '' === $outcome ? self::FEEDBACK_STATUS_OPEN : self::FEEDBACK_STATUS_DONE,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		$this->feedback_changed();

		return false !== $result;
	}

	// -------------------------------------------------------------------------
	// Emails about new feedback (see Erdo_Draft_Links_Digest)
	// -------------------------------------------------------------------------

	/**
	 * Visitor feedback on a link nobody was emailed about yet, oldest first.
	 *
	 * @return object[]
	 */
	public function get_unnotified_feedback( int $link_id ): array {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE link_id = %d AND notified_at IS NULL AND user_id = 0 ORDER BY id ASC LIMIT 100", $link_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return int[] Links with feedback older than $min_age seconds still waiting for its email.
	 */
	public function get_links_awaiting_digest( int $min_age ): array {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM `{$table}` WHERE notified_at IS NULL AND user_id = 0 AND link_id > 0 AND created_at < %s LIMIT 50", gmdate( 'Y-m-d H:i:s', time() - $min_age ) ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int[] $ids
	 */
	public function mark_notified( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		global $wpdb;

		$table        = esc_sql( $this->feedback_table );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET notified_at = %s WHERE id IN ( {$placeholders} )", array_merge( array( gmdate( 'Y-m-d H:i:s' ) ), $ids ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Replies for the given top-level items, oldest first, keyed by parent id.
	 *
	 * @param int[] $parent_ids
	 * @return array<int, object[]>
	 */
	public function get_replies( array $parent_ids ): array {
		$parent_ids = array_values( array_filter( array_map( 'intval', $parent_ids ) ) );
		if ( ! $parent_ids ) {
			return array();
		}

		global $wpdb;

		$table        = esc_sql( $this->feedback_table );
		$placeholders = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE parent_id IN ( {$placeholders} ) ORDER BY id ASC", $parent_ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row->parent_id ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Top-level feedback items on a post across all its links (editor view).
	 */
	public function get_feedback_for_post( int $post_id, int $limit = 200 ): array {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE post_id = %d AND parent_id = 0 ORDER BY id DESC LIMIT %d", $post_id, $limit ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows ?: array();
	}

	public function count_open_feedback( int $post_id ): int {
		$cache_key = $this->count_key( 'open_' . $post_id );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;

		$table      = esc_sql( $this->feedback_table );
		$open_types = self::OPEN_TYPES_SQL;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE post_id = %d AND parent_id = 0 AND type IN ( {$open_types} ) AND status = %s",
				$post_id,
				self::FEEDBACK_STATUS_OPEN
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_set( $cache_key, (int) $count, self::CACHE_GROUP, self::COUNT_TTL );

		return (int) $count;
	}

	public static function get_feedback_status_label( string $status ): string {
		if ( self::FEEDBACK_STATUS_DONE === $status ) {
			return __( 'Resolved', 'erdo-draft-links' );
		}

		return __( 'Open', 'erdo-draft-links' );
	}

	/**
	 * $query keys (all optional): post_id, link_id, author_id (see links),
	 * status 'open' | 'resolved' | 'decisions' | 'approvals' | 'all'.
	 */
	public function get_feedback_paginated( int $page, int $per_page, array $query = array() ): array {
		global $wpdb;

		$table = esc_sql( $this->feedback_table );
		list( $where, $args ) = $this->feedback_where( $query );

		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;

		// $where is built only from fixed SQL and placeholders (links_where/feedback_where); its values are in $args.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $args ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $rows ?: array();
	}

	public function get_feedback_count( array $query = array() ): int {
		$query = array_filter( $query );
		ksort( $query );
		// Per-author counts also depend on who each post belongs to.
		$scope     = empty( $query['author_id'] ) ? '' : wp_cache_get_last_changed( 'posts' );
		$cache_key = $this->count_key( 'count_' . wp_json_encode( $query ) . $scope );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;

		$table = esc_sql( $this->feedback_table );
		list( $where, $args ) = $this->feedback_where( $query );
		$sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		wp_cache_set( $cache_key, (int) $count, self::CACHE_GROUP, self::COUNT_TTL );

		return (int) $count;
	}

	/**
	 * Open (unresolved) comments, notes and change requests per link.
	 *
	 * @param int[] $link_ids
	 * @return array<int, int> Link id => count; links with none are left out.
	 */
	public function count_open_feedback_by_link( array $link_ids ): array {
		$link_ids = array_values( array_filter( array_map( 'intval', $link_ids ) ) );
		if ( ! $link_ids ) {
			return array();
		}

		global $wpdb;

		$table        = esc_sql( $this->feedback_table );
		$open_types   = self::OPEN_TYPES_SQL;
		$placeholders = implode( ',', array_fill( 0, count( $link_ids ), '%d' ) );
		$args         = array_merge( $link_ids, array( self::FEEDBACK_STATUS_OPEN ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT link_id, COUNT(*) AS n FROM `{$table}` WHERE link_id IN ( {$placeholders} ) AND parent_id = 0 AND type IN ( {$open_types} ) AND status = %s GROUP BY link_id", $args ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->link_id ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * @return array{0: string, 1: array} WHERE clause with placeholders, and its arguments.
	 */
	private function feedback_where( array $query ): array {
		global $wpdb;

		$where = array( 'parent_id = 0' );
		$args  = array();

		foreach ( array( 'post_id', 'link_id' ) as $key ) {
			$id = (int) ( $query[ $key ] ?? 0 );
			if ( $id > 0 ) {
				$where[] = "{$key} = %d";
				$args[]  = $id;
			}
		}

		switch ( $query['status'] ?? 'all' ) {
			case 'open':
				$where[] = 'status = %s AND type IN ( ' . self::OPEN_TYPES_SQL . ' )';
				$args[]  = self::FEEDBACK_STATUS_OPEN;
				break;
			case 'internal':
				$where[] = 'type = %s';
				$args[]  = self::FEEDBACK_TYPE_INTERNAL;
				break;
			case 'resolved':
				$where[] = 'status = %s AND type <> %s';
				array_push( $args, self::FEEDBACK_STATUS_DONE, self::FEEDBACK_TYPE_APPROVAL );
				break;
			case 'approvals':
				$where[] = 'type = %s';
				$args[]  = self::FEEDBACK_TYPE_APPROVAL;
				break;
			case 'decisions':
				$where[] = 'type IN ( %s, %s )';
				array_push( $args, self::FEEDBACK_TYPE_APPROVAL, self::FEEDBACK_TYPE_CHANGES );
				break;
		}

		$author_id = (int) ( $query['author_id'] ?? 0 );
		if ( $author_id > 0 ) {
			$where[] = "post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_author = %d )";
			$args[]  = $author_id;
		}

		return array( implode( ' AND ', $where ), $args );
	}

	public function delete_feedback( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->feedback_table, array( 'parent_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (bool) $wpdb->delete( $this->feedback_table, array( 'id' => $id ), array( '%d' ) );
		$this->feedback_changed();

		return $deleted;
	}

	public function delete_feedback_by_post( int $post_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->feedback_table, array( 'post_id' => $post_id ), array( '%d' ) );
		$this->feedback_changed();
	}

	/**
	 * Active links that expire within the next $within seconds, were created
	 * at least $min_age seconds ago (so a 24-hour link doesn't warn the moment
	 * it is made), and haven't had their "expires soon" email yet.
	 *
	 * @return object[]
	 */
	public function get_links_expiring_soon( int $within = DAY_IN_SECONDS, int $min_age = DAY_IN_SECONDS ): array {
		global $wpdb;

		$table = esc_sql( $this->table );
		$now   = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE is_active = 1 AND expiry_notified_at IS NULL AND expires_at IS NOT NULL AND expires_at > %s AND expires_at <= %s AND created_at <= %s AND review_status <> %s ORDER BY expires_at ASC LIMIT 100",
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now + $within ),
				gmdate( 'Y-m-d H:i:s', $now - $min_age ),
				self::REVIEW_APPROVED
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}

	/**
	 * Invited reviewers to remind once: no decision yet, and the link either
	 * expires within a day or (without an expiry) was sent three days ago.
	 *
	 * @return object[]
	 */
	public function get_links_to_remind(): array {
		global $wpdb;

		$table = esc_sql( $this->table );
		$now   = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE remind = 1 AND reminded_at IS NULL AND invited_email <> '' AND is_active = 1 AND review_status = %s AND invited_at <= %s AND ( ( expires_at IS NOT NULL AND expires_at > %s AND expires_at <= %s ) OR ( expires_at IS NULL AND invited_at <= %s ) ) LIMIT 100",
				self::REVIEW_PENDING,
				gmdate( 'Y-m-d H:i:s', $now - 12 * HOUR_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now + DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Open feedback per post and link, for the weekly summary.
	 *
	 * @return object[] Rows with post_id, link_id and total.
	 */
	public function get_open_feedback_groups(): array {
		global $wpdb;

		$table      = esc_sql( $this->feedback_table );
		$open_types = self::OPEN_TYPES_SQL;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, link_id, COUNT(*) AS total FROM `{$table}` WHERE parent_id = 0 AND type IN ( {$open_types} ) AND status = %s GROUP BY post_id, link_id ORDER BY MAX( id ) DESC LIMIT 1000",
				self::FEEDBACK_STATUS_OPEN
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Links that still open and have no decision yet, oldest first.
	 *
	 * @return object[]
	 */
	public function get_links_awaiting_review(): array {
		global $wpdb;

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE is_active = 1 AND review_status = %s AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id ASC LIMIT 1000",
				self::REVIEW_PENDING,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return object[]
	 */
	public function get_links_approved_since( int $since ): array {
		global $wpdb;

		$table = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE review_status = %s AND reviewed_at >= %s ORDER BY reviewed_at DESC LIMIT 1000",
				self::REVIEW_APPROVED,
				gmdate( 'Y-m-d H:i:s', $since )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function mark_expiry_notified( object $link ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $this->table, array( 'expiry_notified_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $link->id ), array( '%s' ), array( '%d' ) );
		$this->flush_link_cache( $link );
	}

	public function delete_expired_links( int $older_than_days = 7 ): int {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $older_than_days * DAY_IN_SECONDS ) );
		$table  = esc_sql( $this->table );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$table}` WHERE expires_at IS NOT NULL AND expires_at < %s",
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $deleted;
	}

}
