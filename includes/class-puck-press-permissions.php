<?php
/**
 * Role-based access for the Puck Press admin.
 *
 * Admins (manage_options) get everything. Content users (edit_others_posts,
 * i.e. Editors) can edit games, players and game recaps only.
 *
 * @package Puck_Press
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Puck_Press_Permissions {

	/** Full access: settings, sources, templates, seasons, API keys. */
	const CAP_ADMIN = 'manage_options';

	/** Content access: games, players, recaps. Editors and Admins have it; Authors don't. */
	const CAP_CONTENT = 'edit_others_posts';

	/** Tab slugs a content (non-admin) user may open. */
	const CONTENT_TABS = array( 'teams', 'game-summary' );

	public static function is_admin_user(): bool {
		return current_user_can( self::CAP_ADMIN );
	}

	public static function can_edit_content(): bool {
		return current_user_can( self::CAP_CONTENT );
	}

	/**
	 * Every admin tab, slug => label, in nav order.
	 */
	public static function all_tabs(): array {
		return array(
			'teams'        => 'Teams',
			'schedule'     => 'Schedule',
			'roster'       => 'Roster',
			'record'       => 'Record',
			'stats'        => 'Stats',
			'cron'         => 'Cron',
			'game-summary' => 'Past Game Summary',
			'insta-post'   => 'Insta Post',
			'post-slider'  => 'Post Slider',
			'league-news'  => 'League News',
			'player-page'  => 'Player Page',
			'awards'       => 'Awards',
			'archives'     => 'Archives',
			'site-pulse'   => 'Site Pulse',
			'api'          => 'API',
		);
	}

	/**
	 * Tabs the current user may open.
	 */
	public static function allowed_tabs(): array {
		$tabs = self::all_tabs();
		if ( self::is_admin_user() ) {
			return $tabs;
		}
		return array_intersect_key( $tabs, array_flip( self::CONTENT_TABS ) );
	}

	/**
	 * The tab this request is on, limited to tabs the user may open.
	 * Used by both the tab router and script enqueueing so they always agree.
	 *
	 * @param mixed $requested Raw tab value, usually $_GET['tab'].
	 */
	public static function resolve_tab( $requested ): string {
		$tab = sanitize_key( (string) $requested );
		return array_key_exists( $tab, self::allowed_tabs() ) ? $tab : 'teams';
	}

	/**
	 * End an AJAX request with a 403 unless the user has $cap.
	 */
	public static function ajax_require( string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
	}
}
