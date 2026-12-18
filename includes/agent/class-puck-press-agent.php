<?php
/**
 * AI agent abilities for Puck Press.
 *
 * Registers puck-press/* abilities with the WordPress Abilities API (WP 6.9+)
 * and answers the Site Agent plugin's filters (shortcode ownership, search,
 * describe, audit, team scope). Without the Abilities API, or without Site
 * Agent, this file only adds hooks that never fire.
 *
 * Conventions shared with Site Agent:
 * - Content edits target one team (team_id). Display edits target one group
 *   (a schedule or roster), and need access to every team in it.
 * - Write abilities accept dry_run. A dry run changes nothing and returns
 *   { dry_run, summary, diff, requires_confirmation, confirmation_reason }.
 * - A real run returns { ok, summary, team_id, scope, object_ref, undo }.
 *   undo calls puck-press/restore-snapshot, which puts the stored rows or
 *   options back exactly, and refuses if they changed again since.
 *
 * @package Puck_Press
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Puck_Press_Agent {

	const NS          = 'puck-press';
	const SNAP_PREFIX = 'pp_agent_snap_';

	/** Player columns an agent may change. */
	const PLAYER_FIELDS = array( 'number', 'name', 'pos', 'ht', 'wt', 'shoots', 'hometown', 'last_team', 'year_in_school', 'major' );

	/** Game fields an agent may change (same list as the admin game editor). */
	const GAME_FIELDS = array( 'game_date', 'game_time', 'home_or_away', 'game_status', 'target_score', 'opponent_score', 'venue', 'promo_header', 'promo_text', 'promo_img_url', 'promo_ticket_link', 'post_link' );

	/** Words that say what kind of thing is wanted, not which one. */
	const SEARCH_NOISE = array( 'player', 'players', 'roster', 'jersey', 'number', 'num', 'game', 'games', 'schedule', 'score', 'scores', 'team', 'vs', 'versus', 'against', 'hockey', 'coach' );

	private static array $team_names = array();

	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );

		add_filter( 'site_agent_shortcode_owners', array( __CLASS__, 'shortcode_owners' ) );
		add_filter( 'site_agent_team_choices', array( __CLASS__, 'team_choices' ) );
		add_filter( 'site_agent_page_team_ids', array( __CLASS__, 'page_team_ids' ), 10, 2 );
		add_filter( 'site_agent_search', array( __CLASS__, 'search' ), 10, 4 );
		add_filter( 'site_agent_describe', array( __CLASS__, 'describe' ), 10, 2 );
		add_filter( 'site_agent_audit', array( __CLASS__, 'audit' ), 10, 2 );
	}

	// ---------------------------------------------------------------------
	// Loading and permissions
	// ---------------------------------------------------------------------

	private static function load(): void {
		$dir = plugin_dir_path( __DIR__ );
		require_once $dir . 'class-puck-press-wpdb-utils-base-abstract.php';
		require_once $dir . 'teams/class-puck-press-teams-wpdb-utils.php';
		require_once $dir . 'schedule/class-puck-press-schedules-wpdb-utils.php';
		require_once $dir . 'schedule/class-puck-press-game-mods-repository.php';
		require_once $dir . 'schedule/class-puck-press-team-source-importer.php';
		require_once $dir . 'roster/class-puck-press-roster-registry-wpdb-utils.php';
		require_once $dir . 'roster/class-puck-press-roster-normalizer.php';
		require_once $dir . 'roster/class-puck-press-roster-process-acha-url.php';
		require_once $dir . 'roster/class-puck-press-roster-process-acha-stats.php';
		require_once $dir . 'roster/class-puck-press-roster-process-usphl-url.php';
		require_once $dir . 'roster/class-puck-press-roster-process-csv-data.php';
		require_once $dir . 'roster/class-puck-press-team-roster-importer.php';
		require_once dirname( $dir ) . '/public/templates/class-puck-press-template-manager-abstract.php';
		require_once dirname( $dir ) . '/public/templates/class-puck-press-schedule-template-manager.php';
		require_once dirname( $dir ) . '/public/templates/class-puck-press-roster-template-manager.php';
	}

	/** Can edit games and players at all (the agent role, or an Editor/Admin). */
	public static function can_content(): bool {
		$cap = class_exists( 'Puck_Press_Permissions' ) ? Puck_Press_Permissions::CAP_CONTENT : 'edit_others_posts';
		return current_user_can( 'pp_manage_content' ) || current_user_can( $cap );
	}

	/** Can change templates and colors through the agent at all (Editors and Admins; wp-admin screens stay admin-only). */
	public static function can_display_any(): bool {
		$cap = class_exists( 'Puck_Press_Permissions' ) ? Puck_Press_Permissions::CAP_CONTENT : 'edit_others_posts';
		return current_user_can( 'pp_manage_display' ) || current_user_can( 'manage_options' ) || current_user_can( $cap );
	}

	/** Team scope, decided by Site Agent (true when it is not installed). */
	public static function can_team( int $team_id ): bool {
		return (bool) apply_filters( 'site_agent_user_can_team', true, get_current_user_id(), $team_id );
	}

	/** @return true|WP_Error */
	private static function check_team( int $team_id ) {
		if ( ! self::can_content() ) {
			return new WP_Error( 'pp_agent_forbidden', 'This account cannot change Puck Press games or players.' );
		}
		if ( ! self::team( $team_id ) ) {
			return new WP_Error( 'pp_agent_not_found', "There is no team with id $team_id. Use puck-press/list-teams." );
		}
		if ( ! self::can_team( $team_id ) ) {
			return new WP_Error( 'pp_agent_out_of_scope', sprintf( 'This account is not allowed to change %s. Ask the site administrator if that should change.', self::team_name( $team_id ) ) );
		}
		return true;
	}

	/** @return true|WP_Error A group's display needs access to every team in it. */
	private static function check_group( string $type, int $group_id ) {
		if ( ! self::can_display_any() ) {
			return new WP_Error( 'pp_agent_forbidden', 'This account cannot change how schedules and rosters look.' );
		}
		$group = self::group( $type, $group_id );
		if ( ! $group ) {
			return new WP_Error( 'pp_agent_not_found', "There is no $type with id $group_id. Use puck-press/list-groups." );
		}
		foreach ( $group['team_ids'] as $tid ) {
			if ( ! self::can_team( (int) $tid ) ) {
				return new WP_Error( 'pp_agent_out_of_scope', sprintf( 'The %s "%s" shows %s, which this account is not allowed to change, so only an administrator can restyle it.', $type, $group['name'], self::team_name( (int) $tid ) ) );
			}
		}
		return true;
	}

	// ---------------------------------------------------------------------
	// Lookups
	// ---------------------------------------------------------------------

	private static function teams(): array {
		self::load();
		return ( new Puck_Press_Teams_Wpdb_Utils() )->get_all_teams();
	}

	private static function team( int $team_id ): ?array {
		self::load();
		return ( new Puck_Press_Teams_Wpdb_Utils() )->get_team_by_id( $team_id );
	}

	private static function team_name( int $team_id ): string {
		if ( ! isset( self::$team_names[ $team_id ] ) ) {
			$t                             = self::team( $team_id );
			self::$team_names[ $team_id ] = $t ? (string) $t['name'] : "team $team_id";
		}
		return self::$team_names[ $team_id ];
	}

	/** One schedule or roster group with its team ids, or null. */
	private static function group( string $type, int $id ): ?array {
		self::load();
		if ( 'schedule' === $type ) {
			$u   = new Puck_Press_Schedules_Wpdb_Utils();
			$row = $u->get_schedule_by_id( $id );
			$ids = $row ? $u->get_schedule_team_ids( $id ) : array();
		} elseif ( 'roster' === $type ) {
			$u   = new Puck_Press_Roster_Registry_Wpdb_Utils();
			$row = $u->get_roster_by_id( $id );
			$ids = $row ? $u->get_roster_team_ids( $id ) : array();
		} else {
			return null;
		}
		if ( ! $row ) {
			return null;
		}
		return array(
			'type'     => $type,
			'id'       => (int) $row['id'],
			'slug'     => (string) $row['slug'],
			'name'     => (string) $row['name'],
			'is_main'  => ! empty( $row['is_main'] ),
			'team_ids' => array_map( 'intval', $ids ),
		);
	}

	private static function groups( string $type ): array {
		self::load();
		$rows = 'schedule' === $type
			? ( new Puck_Press_Schedules_Wpdb_Utils() )->get_all_schedules()
			: ( new Puck_Press_Roster_Registry_Wpdb_Utils() )->get_all_rosters();
		return array_values( array_filter( array_map( static fn( $r ) => self::group( $type, (int) $r['id'] ), $rows ) ) );
	}

	/** Names of the schedules a team's games show on. */
	private static function schedules_for_team( int $team_id ): array {
		self::load();
		$u = new Puck_Press_Schedules_Wpdb_Utils();
		$names = array();
		foreach ( $u->get_schedule_ids_for_team( $team_id ) as $sid ) {
			$row = $u->get_schedule_by_id( (int) $sid );
			if ( $row ) {
				$names[] = $row['name'];
			}
		}
		return $names;
	}

	private static function player( int $team_id, string $player_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}pp_team_players_display WHERE team_id = %d AND player_id = %s LIMIT 1", $team_id, $player_id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	private static function game( int $team_id, string $game_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}pp_team_games_display WHERE team_id = %d AND game_id = %s LIMIT 1", $team_id, $game_id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	private static function player_out( array $p ): array {
		$team_id = (int) $p['team_id'];
		return array(
			'team_id'        => $team_id,
			'team'           => self::team_name( $team_id ),
			'player_id'      => (string) $p['player_id'],
			'name'           => (string) $p['name'],
			'number'         => (string) $p['number'],
			'pos'            => (string) $p['pos'],
			'ht'             => (string) $p['ht'],
			'wt'             => (string) $p['wt'],
			'shoots'         => (string) $p['shoots'],
			'hometown'       => (string) $p['hometown'],
			'last_team'      => (string) $p['last_team'],
			'year_in_school' => (string) $p['year_in_school'],
			'major'          => (string) $p['major'],
			'headshot'       => (string) $p['headshot_link'],
			'background'     => (string) ( $p['hero_image_url'] ?? '' ),
			'you_can_edit'   => self::can_content() && self::can_team( $team_id ),
		);
	}

	private static function game_out( array $g ): array {
		$team_id = (int) $g['team_id'];
		$score   = ( null === $g['target_score'] && null === $g['opponent_score'] ) ? null : $g['target_score'] . '-' . $g['opponent_score'];
		return array(
			'team_id'        => $team_id,
			'team'           => self::team_name( $team_id ),
			'game_id'        => (string) $g['game_id'],
			'date'           => $g['game_timestamp'] ? substr( (string) $g['game_timestamp'], 0, 10 ) : null,
			'day'            => (string) $g['game_date_day'],
			'time'           => (string) $g['game_time'],
			'opponent'       => (string) $g['opponent_team_name'],
			'home_or_away'   => (string) $g['home_or_away'],
			'score'          => $score,
			'status'         => (string) $g['game_status'],
			'venue'          => (string) $g['venue'],
			'promo_header'   => (string) $g['promo_header'],
			'ticket_link'    => (string) $g['promo_ticket_link'],
			'recap_link'     => (string) $g['post_link'],
			'you_can_edit'   => self::can_content() && self::can_team( $team_id ),
		);
	}

	// ---------------------------------------------------------------------
	// Registration
	// ---------------------------------------------------------------------

	public static function register_category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::NS,
				array(
					'label'       => 'Puck Press',
					'description' => 'Hockey teams, rosters, schedules, and how they look.',
				)
			);
		}
	}

	private static function ro(): array {
		return array(
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	}

	private static function rw( bool $destructive = false ): array {
		return array(
			'annotations' => array(
				'readonly'    => false,
				'destructive' => $destructive,
				'idempotent'  => true,
			),
		);
	}

	private static function obj( array $props, array $required = array() ): array {
		$s = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $props ?: new stdClass(),
		);
		if ( $required ) {
			$s['required'] = $required;
		}
		return $s;
	}

	private static function dry(): array {
		return array(
			'type'        => 'boolean',
			'description' => 'true = only show what would change.',
		);
	}

	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$id       = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$content  = static fn() => self::can_content();
		// Team scope is checked inside each ability (check_team) so the refusal can say why.
		$by_team  = $content;
		$abilities = array(
			'list-teams'           => array(
				'label'       => 'List teams',
				'description' => 'All Puck Press teams with their ids, which schedules and rosters show them, and whether you may edit them. Sites can have many teams: when the user does not say which team, ask.',
				'input'       => self::obj( array() ),
				'perm'        => $content,
				'run'         => 'list_teams',
				'meta'        => self::ro(),
			),
			'list-groups'          => array(
				'label'       => 'List schedules and rosters',
				'description' => 'Schedule and roster groups (what [pp-schedule schedule="slug"] and [pp-roster roster="slug"] show), their teams, current template, and whether you may change how they look.',
				'input'       => self::obj( array() ),
				'perm'        => $content,
				'run'         => 'list_groups',
				'meta'        => self::ro(),
			),
			'find-player'          => array(
				'label'       => 'Find a player',
				'description' => 'Find players by name or jersey number, optionally on one team. Returns team_id and player_id for the update tools. If the same name is on two teams, ask which one.',
				'input'       => self::obj(
					array(
						'query'   => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'team_id' => $id,
					),
					array( 'query' )
				),
				'perm'        => $content,
				'run'         => 'find_player',
				'meta'        => self::ro(),
			),
			'find-game'            => array(
				'label'       => 'Find games',
				'description' => 'List games, newest first for past games and soonest first for upcoming ones. Filter by team, opponent name, or date (YYYY-MM-DD). Returns team_id and game_id for update-game.',
				'input'       => self::obj(
					array(
						'team_id'  => $id,
						'opponent' => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'date'     => array(
							'type'    => 'string',
							'pattern' => '^\d{4}-\d{2}-\d{2}$',
						),
						'when'     => array(
							'type' => 'string',
							'enum' => array( 'upcoming', 'past', 'all' ),
						),
						'limit'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
					)
				),
				'perm'        => $content,
				'run'         => 'find_game',
				'meta'        => self::ro(),
			),
			'get-display-settings' => array(
				'label'       => 'Get schedule or roster look',
				'description' => 'The current template and colors of one schedule or roster group, the color names you can change, and the other templates available.',
				'input'       => self::obj(
					array(
						'group_type' => array(
							'type' => 'string',
							'enum' => array( 'schedule', 'roster' ),
						),
						'group_id'   => $id,
						'template'   => array(
							'type'        => 'string',
							'maxLength'   => 60,
							'description' => 'Show this template\'s colors instead of the current one.',
						),
					),
					array( 'group_type', 'group_id' )
				),
				'perm'        => $content,
				'run'         => 'get_display_settings',
				'meta'        => self::ro(),
			),
			'update-player-fields' => array(
				'label'       => 'Update player details',
				'description' => 'Change a player\'s number, name, position, height, weight, shoots, hometown, last team, year or major on ONE team. Use find-player first. Send only the fields that change.',
				'input'       => self::obj(
					array(
						'team_id'   => $id,
						'player_id' => array(
							'type'      => 'string',
							'maxLength' => 128,
						),
						'fields'    => self::obj(
							array(
								'number'         => array(
									'type'    => 'string',
									'pattern' => '^[0-9]{0,3}$',
								),
								'name'           => array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => 100,
								),
								'pos'            => array(
									'type'      => 'string',
									'maxLength' => 16,
								),
								'ht'             => array(
									'type'      => 'string',
									'maxLength' => 16,
								),
								'wt'             => array(
									'type'      => 'string',
									'maxLength' => 16,
								),
								'shoots'         => array(
									'type'      => 'string',
									'maxLength' => 8,
								),
								'hometown'       => array(
									'type'      => 'string',
									'maxLength' => 120,
								),
								'last_team'      => array(
									'type'      => 'string',
									'maxLength' => 120,
								),
								'year_in_school' => array(
									'type'      => 'string',
									'maxLength' => 60,
								),
								'major'          => array(
									'type'      => 'string',
									'maxLength' => 120,
								),
							)
						),
						'dry_run'   => self::dry(),
					),
					array( 'team_id', 'player_id', 'fields' )
				),
				'perm'        => $by_team,
				'run'         => 'update_player_fields',
				'meta'        => self::rw(),
			),
			'update-player-photo'  => array(
				'label'       => 'Change a player photo',
				'description' => 'Set a player\'s headshot or player-page background photo. Get the photo with site-agent-request-image-upload first, then pass its upload_token as image.',
				'input'       => self::obj(
					array(
						'team_id'   => $id,
						'player_id' => array(
							'type'      => 'string',
							'maxLength' => 128,
						),
						'which'     => array(
							'type' => 'string',
							'enum' => array( 'headshot', 'background' ),
						),
						'image'     => self::image_schema(),
						'dry_run'   => self::dry(),
					),
					array( 'team_id', 'player_id', 'which', 'image' )
				),
				'perm'        => static fn( $in ) => $by_team( $in ) && current_user_can( 'upload_files' ),
				'run'         => 'update_player_photo',
				'meta'        => self::rw(),
			),
			'hide-player'          => array(
				'label'       => 'Hide a player',
				'description' => 'Remove a player from the team\'s roster on the site (for example, they left the team). Can be undone.',
				'input'       => self::obj(
					array(
						'team_id'   => $id,
						'player_id' => array(
							'type'      => 'string',
							'maxLength' => 128,
						),
						'dry_run'   => self::dry(),
					),
					array( 'team_id', 'player_id' )
				),
				'perm'        => $by_team,
				'run'         => 'hide_player',
				'meta'        => self::rw( true ),
			),
			'update-game'          => array(
				'label'       => 'Update a game',
				'description' => 'Change one game of ONE team: score, final status, date, time, home/away, venue, ticket link, recap link or promo text. Use find-game first. target_score is the team\'s own score. game_status: final, final-ot, final-so, or none. Dates YYYY-MM-DD, times HH:MM (24h). The change shows on every schedule that includes this team.',
				'input'       => self::obj(
					array(
						'team_id' => $id,
						'game_id' => array(
							'type'      => 'string',
							'maxLength' => 50,
						),
						'fields'  => self::obj(
							array(
								'game_date'         => array(
									'type'    => 'string',
									'pattern' => '^\d{4}-\d{2}-\d{2}$',
								),
								'game_time'         => array(
									'type'    => 'string',
									'pattern' => '^\d{2}:\d{2}$',
								),
								'home_or_away'      => array(
									'type' => 'string',
									'enum' => array( 'home', 'away' ),
								),
								'game_status'       => array(
									'type' => 'string',
									'enum' => array( 'final', 'final-ot', 'final-so', 'none' ),
								),
								'target_score'      => array(
									'type'    => 'string',
									'pattern' => '^[0-9]{0,2}$',
								),
								'opponent_score'    => array(
									'type'    => 'string',
									'pattern' => '^[0-9]{0,2}$',
								),
								'venue'             => array(
									'type'      => 'string',
									'maxLength' => 150,
								),
								'promo_header'      => array(
									'type'      => 'string',
									'maxLength' => 100,
								),
								'promo_text'        => array(
									'type'      => 'string',
									'maxLength' => 1000,
								),
								'promo_img_url'     => array(
									'type'      => 'string',
									'maxLength' => 2000,
								),
								'promo_ticket_link' => array(
									'type'      => 'string',
									'maxLength' => 2000,
								),
								'post_link'         => array(
									'type'      => 'string',
									'maxLength' => 2000,
								),
							)
						),
						'dry_run' => self::dry(),
					),
					array( 'team_id', 'game_id', 'fields' )
				),
				'perm'        => $by_team,
				'run'         => 'update_game',
				'meta'        => self::rw(),
			),
			'update-display'       => array(
				'label'       => 'Change schedule or roster look',
				'description' => 'Switch the template of one schedule or roster group and/or change its colors (hex like #0a2240). Use get-display-settings first for color names. Colors not sent stay as they are. Always describe the change and get a yes first.',
				'input'       => self::obj(
					array(
						'group_type' => array(
							'type' => 'string',
							'enum' => array( 'schedule', 'roster' ),
						),
						'group_id'   => $id,
						'template'   => array(
							'type'      => 'string',
							'maxLength' => 60,
						),
						'colors'     => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'    => 'string',
								'pattern' => '^#([0-9a-fA-F]{3}){1,2}$',
							),
						),
						'dry_run'    => self::dry(),
					),
					array( 'group_type', 'group_id' )
				),
				'perm'        => static fn() => self::can_display_any(),
				'run'         => 'update_display',
				'meta'        => self::rw(),
			),
			'find-award'           => array(
				'label'       => 'Find awards',
				'description' => 'List awards (what [pp-awards parent="..."] shows) with their players. Pages show each award as "year name", in "shown_as". Filter by words, year, or section (the parent name). Returns award_id for the award tools.',
				'input'       => self::obj(
					array(
						'query'   => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'year'    => array(
							'type'      => 'string',
							'maxLength' => 16,
						),
						'section' => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
					)
				),
				'perm'        => $content,
				'run'         => 'find_awards',
				'meta'        => self::ro(),
			),
			'update-award'         => array(
				'label'       => 'Change an award',
				'description' => 'Rename an award, change its year, section or emoji icon, or show/hide it. The page adds the year in front of the name, so the name should not include the year. Use find-award first.',
				'input'       => self::obj(
					array(
						'award_id' => $id,
						'fields'   => self::obj(
							array(
								'name'    => array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => 255,
								),
								'year'    => array(
									'type'      => 'string',
									'minLength' => 1,
									'maxLength' => 16,
								),
								'section' => array(
									'type'        => 'string',
									'maxLength'   => 255,
									'description' => 'The awards section (parent) it shows under.',
								),
								'icon'    => array(
									'type'        => 'string',
									'maxLength'   => 16,
									'description' => 'An emoji, like 🏆.',
								),
								'shown'   => array( 'type' => 'boolean' ),
							)
						),
						'dry_run'  => self::dry(),
					),
					array( 'award_id', 'fields' )
				),
				'perm'        => $content,
				'run'         => 'update_award',
				'meta'        => self::rw(),
			),
			'create-award'         => array(
				'label'       => 'Create an award',
				'description' => 'Add a new award, like "Rookie of the Year" for 2026, then add players with add-award-player. Give the name without the year. section is the awards section it shows under: use one from find-award.',
				'input'       => self::obj(
					array(
						'name'    => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 255,
						),
						'year'    => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 16,
						),
						'section' => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
						'icon'    => array(
							'type'      => 'string',
							'maxLength' => 16,
						),
						'dry_run' => self::dry(),
					),
					array( 'name', 'year' )
				),
				'perm'        => $content,
				'run'         => 'create_award',
				'meta'        => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			),
			'add-award-player'     => array(
				'label'       => 'Add a player to an award',
				'description' => 'For a player on one of this site\'s rosters, give team_id and player_id from find-player (their photo and team logo are filled in). For a player from another team, give player_name and team_name instead.',
				'input'       => self::obj(
					array(
						'award_id'    => $id,
						'team_id'     => $id,
						'player_id'   => array(
							'type'      => 'string',
							'maxLength' => 128,
						),
						'player_name' => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
						'team_name'   => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
						'position'    => array(
							'type'      => 'string',
							'maxLength' => 32,
						),
						'dry_run'     => self::dry(),
					),
					array( 'award_id' )
				),
				'perm'        => $content,
				'run'         => 'add_award_player',
				'meta'        => self::rw(),
			),
			'remove-award-player'  => array(
				'label'       => 'Remove a player from an award',
				'description' => 'Take one player off an award. award_player_id comes from find-award.',
				'input'       => self::obj(
					array(
						'award_id'        => $id,
						'award_player_id' => $id,
						'dry_run'         => self::dry(),
					),
					array( 'award_id', 'award_player_id' )
				),
				'perm'        => $content,
				'run'         => 'remove_award_player',
				'meta'        => self::rw( true ),
			),
			'refresh-team-data'    => array(
				'label'       => 'Refresh a team from the league',
				'description' => 'Re-import one team\'s schedule and roster from its league sources now, instead of waiting for the nightly update. Your own edits are kept.',
				'input'       => self::obj( array( 'team_id' => $id ), array( 'team_id' ) ),
				'perm'        => $by_team,
				'run'         => 'refresh_team_data',
				'meta'        => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			),
			'restore-snapshot'     => array(
				'label'       => 'Restore a Puck Press change',
				'description' => 'Used by site-agent-undo to put a player, game or display setting back. Call site-agent-undo instead of this.',
				'input'       => self::obj(
					array(
						'snapshot' => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
					),
					array( 'snapshot' )
				),
				'perm'        => $content,
				'run'         => 'restore_snapshot',
				'meta'        => self::rw(),
			),
		);

		foreach ( $abilities as $name => $a ) {
			wp_register_ability(
				self::NS . '/' . $name,
				array(
					'label'               => $a['label'],
					'description'         => $a['description'],
					'category'            => self::NS,
					'input_schema'        => $a['input'],
					'permission_callback' => $a['perm'],
					'execute_callback'    => array( __CLASS__, $a['run'] ),
					'meta'                => $a['meta'],
				)
			);
		}
	}

	private static function image_schema(): array {
		if ( class_exists( 'Site_Agent_Uploads' ) ) {
			return Site_Agent_Uploads::image_schema();
		}
		return self::obj(
			array(
				'attachment_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Read abilities
	// ---------------------------------------------------------------------

	public static function list_teams( $in = array() ): array {
		self::load();
		$s = new Puck_Press_Schedules_Wpdb_Utils();
		$r = new Puck_Press_Roster_Registry_Wpdb_Utils();
		global $wpdb;
		$out = array();
		foreach ( self::teams() as $t ) {
			$tid   = (int) $t['id'];
			$out[] = array(
				'team_id'      => $tid,
				'name'         => (string) $t['name'],
				'slug'         => (string) $t['slug'],
				'players'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}pp_team_players_display WHERE team_id = %d", $tid ) ),
				'games'        => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}pp_team_games_display WHERE team_id = %d", $tid ) ),
				'schedule_ids' => array_map( 'intval', $s->get_schedule_ids_for_team( $tid ) ),
				'roster_ids'   => array_map( 'intval', $r->get_roster_ids_for_team( $tid ) ),
				'you_can_edit' => self::can_content() && self::can_team( $tid ),
			);
		}
		return array( 'teams' => $out );
	}

	public static function list_groups( $in = array() ): array {
		$out = array();
		foreach ( array( 'schedule', 'roster' ) as $type ) {
			foreach ( self::groups( $type ) as $g ) {
				$manager = self::manager( $type, $g['id'] );
				$out[]   = array(
					'group_type'           => $type,
					'group_id'             => $g['id'],
					'name'                 => $g['name'],
					'slug'                 => $g['slug'],
					'shortcode'            => sprintf( '[pp-%1$s %1$s="%2$s"]', $type, $g['slug'] ),
					'is_main'              => $g['is_main'],
					'teams'                => array_map( static fn( $t ) => self::team_name( $t ), $g['team_ids'] ),
					'template'             => (string) $manager->get_current_template_key(),
					'you_can_change_look'  => true === self::check_group( $type, $g['id'] ),
				);
			}
		}
		return array(
			'groups' => $out,
			'note'   => 'Edits to games and players are made per team and show on every group that includes the team. Template and colors are set per group.',
		);
	}

	public static function find_player( $in ): array {
		global $wpdb;
		$q       = trim( (string) $in['query'] );
		$team_id = (int) ( $in['team_id'] ?? 0 );
		$num     = preg_match( '/^#?\s*(\d{1,3})$/', $q, $m ) ? $m[1] : null;
		$table   = "{$wpdb->prefix}pp_team_players_display";
		if ( null !== $num ) {
			$sql  = "SELECT * FROM $table WHERE number = %s" . ( $team_id ? ' AND team_id = %d' : '' ) . ' LIMIT 20';
			$rows = $wpdb->get_results( $team_id ? $wpdb->prepare( $sql, $num, $team_id ) : $wpdb->prepare( $sql, $num ), ARRAY_A );
		} else {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$sql  = "SELECT * FROM $table WHERE name LIKE %s" . ( $team_id ? ' AND team_id = %d' : '' ) . ' LIMIT 20';
			$rows = $wpdb->get_results( $team_id ? $wpdb->prepare( $sql, $like, $team_id ) : $wpdb->prepare( $sql, $like ), ARRAY_A );
			if ( ! $rows ) {
				// Word-by-word fallback: "Jake Miller" still finds "Jacob Miller".
				$hits = array();
				foreach ( self::all_players( $team_id ) as $p ) {
					$score = self::match_score( self::words( $q ), (string) $p['name'] );
					if ( $score > 0 ) {
						$hits[] = array( $score, $p );
					}
				}
				usort( $hits, static fn( $a, $b ) => $b[0] <=> $a[0] );
				$rows = array_column( array_slice( $hits, 0, 10 ), 1 );
			}
		}
		$players = array_map( array( __CLASS__, 'player_out' ), (array) $rows );
		$teams   = array_unique( array_column( $players, 'team_id' ) );
		return array(
			'players'   => $players,
			'ambiguous' => count( $players ) > 1,
			'note'      => count( $teams ) > 1 ? 'Players on more than one team matched: ask the user which team.' : ( $players ? null : 'No player matched. Try part of the name, or list-teams to check the team.' ),
		);
	}

	public static function find_game( $in ): array {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $in['team_id'] ) ) {
			$where[] = 'team_id = %d';
			$args[]  = (int) $in['team_id'];
		}
		if ( ! empty( $in['opponent'] ) ) {
			$where[] = 'opponent_team_name LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( (string) $in['opponent'] ) . '%';
		}
		if ( ! empty( $in['date'] ) ) {
			$where[] = 'DATE(game_timestamp) = %s';
			$args[]  = (string) $in['date'];
		}
		$when  = $in['when'] ?? 'all';
		$now   = current_time( 'mysql' );
		$order = 'game_timestamp ASC';
		if ( 'upcoming' === $when ) {
			$where[] = 'game_timestamp >= %s';
			$args[]  = $now;
		} elseif ( 'past' === $when ) {
			$where[] = 'game_timestamp < %s';
			$args[]  = $now;
			$order   = 'game_timestamp DESC';
		}
		$limit = (int) ( $in['limit'] ?? 15 );
		$sql   = "SELECT * FROM {$wpdb->prefix}pp_team_games_display WHERE " . implode( ' AND ', $where ) . " ORDER BY $order LIMIT $limit";
		$rows  = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array(
			'games' => array_map( array( __CLASS__, 'game_out' ), (array) $rows ),
			'note'  => 'score is the team\'s score first, then the opponent\'s.',
		);
	}

	private static function manager( string $type, int $group_id ): Puck_Press_Template_Manager {
		self::load();
		return 'schedule' === $type ? new Puck_Press_Schedule_Template_Manager( $group_id ) : new Puck_Press_Roster_Template_Manager( $group_id );
	}

	/** Saved colors of one template in one group (defaults filled in). */
	private static function group_colors( string $type, int $group_id, string $template ): array {
		$manager = self::manager( $type, $group_id );
		$all     = $manager->get_all_template_colors();
		return (array) ( $all[ $template ] ?? array() );
	}

	public static function get_display_settings( $in ) {
		$type  = (string) $in['group_type'];
		$group = self::group( $type, (int) $in['group_id'] );
		if ( ! $group ) {
			return new WP_Error( 'pp_agent_not_found', 'No such ' . $type . '. Use puck-press/list-groups.' );
		}
		$manager   = self::manager( $type, $group['id'] );
		$current   = (string) $manager->get_current_template_key();
		$meta      = $manager->get_registered_templates_metadata();
		$template  = ! empty( $in['template'] ) ? (string) $in['template'] : $current;
		if ( ! isset( $meta[ $template ] ) ) {
			return new WP_Error( 'pp_agent_bad_template', 'Unknown template. Available: ' . implode( ', ', array_keys( $meta ) ) );
		}
		$labels = $manager->get_all_template_color_labels()[ $template ] ?? array();
		$colors = array();
		foreach ( self::group_colors( $type, $group['id'], $template ) as $key => $value ) {
			$colors[] = array(
				'key'   => $key,
				'label' => $labels[ $key ] ?? ucwords( str_replace( '_', ' ', $key ) ),
				'value' => $value,
			);
		}
		return array(
			'group_type'          => $type,
			'group_id'            => $group['id'],
			'name'                => $group['name'],
			'teams'               => array_map( static fn( $t ) => self::team_name( $t ), $group['team_ids'] ),
			'current_template'    => $current,
			'showing_template'    => $template,
			'templates'           => array_map( static fn( $k, $m ) => array( 'key' => $k, 'name' => $m['name'] ), array_keys( $meta ), $meta ),
			'colors'              => $colors,
			'you_can_change_look' => true === self::check_group( $type, $group['id'] ),
		);
	}

	// ---------------------------------------------------------------------
	// Write abilities
	// ---------------------------------------------------------------------

	private static function preview( string $summary, array $diff, array $risk = array() ): array {
		return array(
			'dry_run'               => true,
			'summary'               => $summary,
			'diff'                  => $diff,
			'requires_confirmation' => (bool) $risk,
			'confirmation_reason'   => $risk ? 'This change ' . implode( ' and ', $risk ) . '.' : null,
		);
	}

	public static function update_player_fields( $in ) {
		$team_id = (int) $in['team_id'];
		$ok      = self::check_team( $team_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$pid    = (string) $in['player_id'];
		$player = self::player( $team_id, $pid );
		if ( ! $player ) {
			return new WP_Error( 'pp_agent_not_found', 'That player is not on ' . self::team_name( $team_id ) . '. Use puck-press/find-player.' );
		}
		$fields = array();
		$diff   = array();
		foreach ( (array) $in['fields'] as $k => $v ) {
			if ( ! in_array( $k, self::PLAYER_FIELDS, true ) ) {
				continue;
			}
			$v = sanitize_text_field( (string) $v );
			if ( (string) $player[ $k ] === $v ) {
				continue;
			}
			$fields[ $k ] = $v;
			$diff[ $k ]   = array(
				'from' => (string) $player[ $k ],
				'to'   => $v,
			);
		}
		if ( ! $fields ) {
			return new WP_Error( 'pp_agent_no_change', 'Those values are already set. Nothing to change.' );
		}
		$what    = sprintf( '%s (%s)', $player['name'], self::team_name( $team_id ) );
		$summary = 'Changed ' . implode( ', ', array_map( static fn( $k, $d ) => sprintf( '%s from "%s" to "%s"', self::field_label( $k ), $d['from'], $d['to'] ), array_keys( $diff ), $diff ) ) . ' for ' . $what;
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview( $summary, $diff );
		}
		return self::write_player( $team_id, $pid, $summary, static fn( $u ) => $u->upsert_player_mod( $team_id, $pid, $fields ) );
	}

	public static function update_player_photo( $in ) {
		$team_id = (int) $in['team_id'];
		$ok      = self::check_team( $team_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$pid    = (string) $in['player_id'];
		$player = self::player( $team_id, $pid );
		if ( ! $player ) {
			return new WP_Error( 'pp_agent_not_found', 'That player is not on ' . self::team_name( $team_id ) . '. Use puck-press/find-player.' );
		}
		$hero    = 'background' === $in['which'];
		$field   = $hero ? 'hero_image_url' : 'headshot_link';
		$label   = $hero ? 'player page background' : 'headshot';
		$summary = sprintf( 'Changed the %s of %s (%s)', $label, $player['name'], self::team_name( $team_id ) );
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview(
				$summary,
				array(
					$field => array(
						'from' => (string) ( $player[ $field ] ?? '' ),
						'to'   => '(the new photo)',
					),
				)
			);
		}
		$attachment_id = self::resolve_image( (array) $in['image'] );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}
		// Same sizes the admin uploader picks: banner-sized for backgrounds, "large" for headshots.
		$url = $hero ? wp_get_attachment_image_url( $attachment_id, '2048x2048' ) : false;
		$url = $url ?: ( wp_get_attachment_image_url( $attachment_id, 'large' ) ?: wp_get_attachment_url( $attachment_id ) );
		if ( ! $url ) {
			return new WP_Error( 'pp_agent_bad_image', 'That file is not an image the site can show.' );
		}
		$alt = trim( (string) ( $in['image']['alt'] ?? '' ) );
		if ( $alt && ! get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}
		$result = self::write_player( $team_id, $pid, $summary, static fn( $u ) => $u->upsert_player_mod( $team_id, $pid, array( $field => esc_url_raw( $url ) ) ) );
		if ( is_array( $result ) ) {
			$result['image_url'] = $url;
		}
		return $result;
	}

	/** @return int|WP_Error */
	private static function resolve_image( array $image ) {
		$id = apply_filters( 'site_agent_resolve_image', null, $image );
		if ( null === $id && ! empty( $image['attachment_id'] ) ) {
			$id = (int) $image['attachment_id'];
		}
		if ( null === $id ) {
			return new WP_Error( 'pp_agent_bad_image', 'No image was given. Use site-agent-request-image-upload to get one from the user.' );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$id = (int) $id;
		if ( ! wp_attachment_is_image( $id ) || ! current_user_can( 'read_post', $id ) ) {
			return new WP_Error( 'pp_agent_bad_image', 'That is not an image in the Media Library.' );
		}
		return $id;
	}

	public static function hide_player( $in ) {
		$team_id = (int) $in['team_id'];
		$ok      = self::check_team( $team_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$pid    = (string) $in['player_id'];
		$player = self::player( $team_id, $pid );
		if ( ! $player ) {
			return new WP_Error( 'pp_agent_not_found', 'That player is not on ' . self::team_name( $team_id ) . '. Use puck-press/find-player.' );
		}
		$summary = sprintf( 'Hid #%s %s from the %s roster', $player['number'], $player['name'], self::team_name( $team_id ) );
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview( $summary, array( 'player' => array( 'from' => 'shown', 'to' => 'hidden' ) ), array( 'removes a player from the roster' ) );
		}
		return self::write_player(
			$team_id,
			$pid,
			$summary,
			static function () use ( $team_id, $pid ) {
				global $wpdb;
				$wpdb->insert(
					$wpdb->prefix . 'pp_team_player_mods',
					array(
						'team_id'     => $team_id,
						'external_id' => $pid,
						'edit_action' => 'delete',
						'edit_data'   => wp_json_encode( array( 'external_id' => $pid ) ),
						'created_at'  => current_time( 'mysql' ),
						'updated_at'  => current_time( 'mysql' ),
					)
				);
			}
		);
	}

	/** Snapshot the player's mod rows, run $change, rebuild, return the result with undo. */
	private static function write_player( int $team_id, string $pid, string $summary, callable $change ): array {
		self::load();
		$snap = self::take_snapshot( 'player', $team_id, $pid );
		$change( new Puck_Press_Teams_Wpdb_Utils() );
		( new Puck_Press_Team_Roster_Importer( $team_id ) )->rebuild_display_from_mods();
		self::seal_snapshot( $snap );
		return array(
			'ok'         => true,
			'summary'    => $summary,
			'team_id'    => $team_id,
			'scope'      => 'data',
			'object_ref' => "pp-player:$team_id:$pid",
			'view_url'   => self::roster_url( $team_id, $pid ),
			'undo'       => array(
				'ability' => self::NS . '/restore-snapshot',
				'input'   => array( 'snapshot' => $snap ),
			),
		);
	}

	public static function update_game( $in ) {
		$team_id = (int) $in['team_id'];
		$ok      = self::check_team( $team_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$gid  = (string) $in['game_id'];
		$game = self::game( $team_id, $gid );
		if ( ! $game ) {
			return new WP_Error( 'pp_agent_not_found', 'That game is not on ' . self::team_name( $team_id ) . '\'s schedule. Use puck-press/find-game.' );
		}
		$fields = array_intersect_key( (array) $in['fields'], array_flip( self::GAME_FIELDS ) );
		if ( ! $fields ) {
			return new WP_Error( 'pp_agent_no_change', 'No game fields were given.' );
		}
		$risk = array();
		foreach ( array( 'promo_img_url', 'promo_ticket_link', 'post_link' ) as $url_field ) {
			if ( isset( $fields[ $url_field ] ) && '' !== $fields[ $url_field ] ) {
				$url = esc_url_raw( (string) $fields[ $url_field ], array( 'https', 'http' ) );
				if ( ! $url ) {
					return new WP_Error( 'pp_agent_bad_url', 'That link is not a web address.' );
				}
				$fields[ $url_field ] = $url;
				$trusted              = class_exists( 'Site_Agent_Trust' ) ? Site_Agent_Trust::is_trusted_url( $url ) : true;
				if ( ! $trusted ) {
					$risk[] = 'links to an outside site (' . wp_parse_url( $url, PHP_URL_HOST ) . ')';
				}
			}
		}
		$out  = self::game_out( $game );
		$diff = array();
		foreach ( $fields as $k => $v ) {
			$from       = array(
				'game_date'         => $out['date'],
				'game_time'         => $out['time'],
				'game_status'       => $out['status'],
				'target_score'      => $game['target_score'],
				'opponent_score'    => $game['opponent_score'],
				'promo_ticket_link' => $game['promo_ticket_link'],
			)[ $k ] ?? ( $game[ $k ] ?? '' );
			$diff[ $k ] = array(
				'from' => (string) $from,
				'to'   => (string) $v,
			);
		}
		$shows   = self::schedules_for_team( $team_id );
		$summary = sprintf(
			'Updated %s for %s vs %s on %s%s',
			implode( ', ', array_map( array( __CLASS__, 'field_label' ), array_keys( $fields ) ) ),
			self::team_name( $team_id ),
			$game['opponent_team_name'],
			$game['game_date_day'],
			$shows ? ' (shows on: ' . implode( ', ', $shows ) . ')' : ''
		);
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview( $summary, $diff, array_unique( $risk ) );
		}
		self::load();
		$snap = self::take_snapshot( 'game', $team_id, $gid );
		( new Puck_Press_Game_Mods_Repository( $team_id ) )->apply_field_edits( $gid, array_map( 'strval', $fields ) );
		( new Puck_Press_Team_Source_Importer( $team_id ) )->rebuild_display_and_cascade();
		self::seal_snapshot( $snap );
		$after = self::game( $team_id, $gid );
		return array(
			'ok'         => true,
			'summary'    => $summary,
			'game'       => $after ? self::game_out( $after ) : null,
			'team_id'    => $team_id,
			'scope'      => 'data',
			'object_ref' => "pp-game:$team_id:$gid",
			'undo'       => array(
				'ability' => self::NS . '/restore-snapshot',
				'input'   => array( 'snapshot' => $snap ),
			),
		);
	}

	public static function update_display( $in ) {
		$type     = (string) $in['group_type'];
		$group_id = (int) $in['group_id'];
		$ok       = self::check_group( $type, $group_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$group    = self::group( $type, $group_id );
		$manager  = self::manager( $type, $group_id );
		$meta     = $manager->get_registered_templates_metadata();
		$current  = (string) $manager->get_current_template_key();
		$template = ! empty( $in['template'] ) ? (string) $in['template'] : $current;
		if ( ! isset( $meta[ $template ] ) ) {
			return new WP_Error( 'pp_agent_bad_template', 'Unknown template. Available: ' . implode( ', ', array_keys( $meta ) ) );
		}
		$saved  = self::group_colors( $type, $group_id, $template );
		$labels = $manager->get_all_template_color_labels()[ $template ] ?? array();
		$new    = $saved;
		$diff   = array();
		foreach ( (array) ( $in['colors'] ?? array() ) as $key => $hex ) {
			$key = sanitize_key( $key );
			$hex = sanitize_hex_color( (string) $hex );
			if ( ! array_key_exists( $key, $saved ) ) {
				return new WP_Error( 'pp_agent_bad_color', "The $template template has no color \"$key\". Its colors: " . implode( ', ', array_keys( $saved ) ) );
			}
			if ( ! $hex ) {
				return new WP_Error( 'pp_agent_bad_color', "\"$key\" needs a hex color like #0a2240." );
			}
			if ( strtolower( (string) $saved[ $key ] ) !== strtolower( $hex ) ) {
				$new[ $key ]                          = $hex;
				$diff[ $labels[ $key ] ?? $key ] = array(
					'from' => (string) $saved[ $key ],
					'to'   => $hex,
				);
			}
		}
		if ( $template !== $current ) {
			$diff['template'] = array(
				'from' => $current,
				'to'   => $template,
			);
		}
		if ( ! $diff ) {
			return new WP_Error( 'pp_agent_no_change', 'The ' . $type . ' already looks like that.' );
		}
		$parts = array();
		if ( isset( $diff['template'] ) ) {
			$parts[] = 'template to ' . $meta[ $template ]['name'];
		}
		if ( count( $diff ) > ( isset( $diff['template'] ) ? 1 : 0 ) ) {
			$parts[] = ( count( $diff ) - ( isset( $diff['template'] ) ? 1 : 0 ) ) . ' color(s)';
		}
		$summary = sprintf( 'Changed the %s "%s": %s', $type, $group['name'], implode( ' and ', $parts ) );
		if ( ! empty( $in['dry_run'] ) ) {
			$risk = array( 'changes how the ' . $type . ' looks for every visitor' );
			if ( count( $group['team_ids'] ) > 1 ) {
				$risk[] = 'affects ' . count( $group['team_ids'] ) . ' teams';
			}
			return self::preview( $summary, $diff, $risk );
		}
		$prefix = "pp_{$type}_{$group_id}_";
		$names  = array( $prefix . 'current_template', $prefix . 'template_colors_' . $template );
		$snap   = self::take_option_snapshot( $type, $group_id, $names );
		if ( $new !== $saved ) {
			$manager->save_template_colors( $template, $new );
		}
		if ( $template !== $current ) {
			$manager->set_current_template_key( $template );
		}
		self::purge_caches();
		self::seal_snapshot( $snap );
		return array(
			'ok'         => true,
			'summary'    => $summary,
			'team_id'    => 1 === count( $group['team_ids'] ) ? $group['team_ids'][0] : null,
			'scope'      => 'display',
			'object_ref' => "pp-$type:$group_id",
			'undo'       => array(
				'ability' => self::NS . '/restore-snapshot',
				'input'   => array( 'snapshot' => $snap ),
			),
		);
	}

	public static function refresh_team_data( $in ) {
		$team_id = (int) $in['team_id'];
		$ok      = self::check_team( $team_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		self::load();
		$games   = ( new Puck_Press_Team_Source_Importer( $team_id ) )->rebuild_team_and_cascade();
		$players = ( new Puck_Press_Team_Roster_Importer( $team_id ) )->rebuild_team_and_cascade();
		$errors  = array_merge( (array) ( $games['errors'] ?? array() ), (array) ( $players['import']['errors'] ?? array() ) );
		return array(
			'ok'         => empty( $errors ),
			'summary'    => 'Refreshed ' . self::team_name( $team_id ) . ' from its league sources',
			'messages'   => array_values( array_filter( array_merge( (array) ( $games['messages'] ?? array() ), (array) ( $players['import']['messages'] ?? array() ) ), 'is_string' ) ),
			'errors'     => array_map( static fn( $e ) => is_array( $e ) ? ( $e['message'] ?? wp_json_encode( $e ) ) : (string) $e, $errors ),
			'team_id'    => $team_id,
			'scope'      => 'data',
			'object_ref' => "pp-team:$team_id",
		);
	}

	// ---------------------------------------------------------------------
	// Awards: site-wide, not per team. Pages show them with
	// [pp-awards parent="Section"] (or award="slug"), titled "year name".
	// ---------------------------------------------------------------------

	private static function awards_db(): Puck_Press_Awards_Wpdb_Utils {
		require_once plugin_dir_path( __DIR__ ) . 'awards/class-puck-press-awards-wpdb-utils.php';
		return new Puck_Press_Awards_Wpdb_Utils();
	}

	/** @return true|WP_Error Awards are shared by every team, so changing them needs access to all of them. */
	private static function check_awards() {
		if ( ! self::can_content() ) {
			return new WP_Error( 'pp_agent_forbidden', 'This account cannot change Puck Press awards.' );
		}
		foreach ( self::teams() as $t ) {
			if ( ! self::can_team( (int) $t['id'] ) ) {
				return new WP_Error( 'pp_agent_out_of_scope', sprintf( 'Awards are shared by every team on this site, and this account is not allowed to change %s, so only an administrator can edit awards.', $t['name'] ) );
			}
		}
		return true;
	}

	/** What the page shows as the award's title. */
	private static function award_title( array $a ): string {
		return trim( $a['year'] . ' ' . $a['name'] );
	}

	/** The name already contains the year, so the page shows it twice. */
	private static function award_year_twice( array $a ): bool {
		return '' !== trim( (string) $a['year'] ) && false !== stripos( (string) $a['name'], trim( (string) $a['year'] ) );
	}

	private static function award_out( array $a ): array {
		$out = array(
			'award_id' => (int) $a['id'],
			'name'     => (string) $a['name'],
			'year'     => (string) $a['year'],
			'section'  => (string) $a['parent_name'],
			'shown_as' => self::award_title( $a ),
			'icon'     => 'image' === $a['icon_type'] ? '(image)' : (string) $a['icon_value'],
			'shown'    => (bool) $a['show_in_shortcode'],
			'players'  => array_map(
				static fn( $p ) => array(
					'award_player_id' => (int) $p['id'],
					'name'            => (string) $p['player_name'],
					'team'            => (string) $p['team_name'],
					'position'        => (string) $p['position'],
					'from_roster'     => ! $p['is_external'],
				),
				self::awards_db()->get_players_for_award( (int) $a['id'] )
			),
		);
		if ( self::award_year_twice( $a ) ) {
			$out['problem'] = 'The name already includes the year, so the page shows the year twice. Remove the year from the name.';
		}
		return $out;
	}

	/** A published page showing this awards section, else any awards page, else the home page. */
	private static function awards_page_url( string $section ): string {
		global $wpdb;
		$rows  = (array) $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND post_content LIKE '%[pp-awards%' ORDER BY post_type = 'page' DESC, ID ASC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$first = null;
		foreach ( $rows as $r ) {
			$first = $first ?? (int) $r['ID'];
			if ( '' !== $section && preg_match( '/parent=["\']' . preg_quote( $section, '/' ) . '["\']/i', (string) $r['post_content'] ) ) {
				return (string) get_permalink( (int) $r['ID'] );
			}
		}
		return $first ? (string) get_permalink( $first ) : home_url( '/' );
	}

	public static function find_awards( $in ) {
		$in      = (array) $in;
		$db      = self::awards_db();
		$year    = trim( (string) ( $in['year'] ?? '' ) );
		$section = trim( (string) ( $in['section'] ?? '' ) );
		$tokens  = self::words( (string) ( $in['query'] ?? '' ) );
		$found   = array();
		foreach ( $db->get_all_awards( '' !== $year ? $year : null ) as $a ) {
			if ( '' !== $section && 0 !== strcasecmp( $section, (string) $a['parent_name'] ) ) {
				continue;
			}
			$score = 0;
			if ( $tokens ) {
				$names = implode( ' ', array_column( $db->get_players_for_award( (int) $a['id'] ), 'player_name' ) );
				$score = self::match_score( $tokens, self::award_title( $a ) . ' ' . $a['parent_name'] . ' ' . $names );
				if ( $score <= 0 ) {
					continue;
				}
			}
			$found[] = array( $score, $a );
		}
		usort( $found, static fn( $x, $y ) => $y[0] <=> $x[0] );
		$sections = array();
		foreach ( $db->get_distinct_parent_names() as $p ) {
			$sections[] = array(
				'section'  => $p,
				'page_url' => self::awards_page_url( $p ),
			);
		}
		return array(
			'awards'       => array_map( static fn( $f ) => self::award_out( $f[1] ), array_slice( $found, 0, 25 ) ),
			'more'         => max( 0, count( $found ) - 25 ),
			'sections'     => $sections,
			'you_can_edit' => true === self::check_awards(),
		);
	}

	public static function update_award( $in ) {
		$ok = self::check_awards();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$award = self::awards_db()->get_award_by_id( (int) $in['award_id'] );
		if ( ! $award ) {
			return new WP_Error( 'pp_agent_not_found', 'There is no award with that id. Use puck-press/find-award.' );
		}
		$cols = array(
			'name'    => 'name',
			'year'    => 'year',
			'section' => 'parent_name',
			'icon'    => 'icon_value',
			'shown'   => 'show_in_shortcode',
		);
		$data = array();
		$diff = array();
		foreach ( $cols as $k => $col ) {
			if ( ! array_key_exists( $k, (array) $in['fields'] ) ) {
				continue;
			}
			$raw = $in['fields'][ $k ];
			if ( 'shown' === $k ) {
				$to   = (int) (bool) $raw;
				$from = (int) $award[ $col ];
				if ( $to !== $from ) {
					$data[ $col ] = $to;
					$diff[ $k ]   = array(
						'from' => $from ? 'shown' : 'hidden',
						'to'   => $to ? 'shown' : 'hidden',
					);
				}
				continue;
			}
			$to = trim( sanitize_text_field( (string) $raw ) );
			if ( in_array( $k, array( 'name', 'year' ), true ) && '' === $to ) {
				return new WP_Error( 'pp_agent_invalid', "An award needs a $k." );
			}
			if ( $to !== (string) $award[ $col ] ) {
				$data[ $col ] = $to;
				$diff[ $k ]   = array(
					'from' => (string) $award[ $col ],
					'to'   => $to,
				);
			}
		}
		if ( ! $data ) {
			return new WP_Error( 'pp_agent_no_change', 'Those values are already set. Nothing to change.' );
		}
		if ( isset( $data['icon_value'] ) ) {
			$data['icon_type'] = 'emoji';
		}
		$risk = array();
		if ( isset( $data['parent_name'] ) ) {
			$risk[] = 'moves the award to a different awards section';
		}
		if ( isset( $data['show_in_shortcode'] ) && ! $data['show_in_shortcode'] ) {
			$risk[] = 'hides the award from the site';
		}
		$after   = array_merge( $award, $data );
		$changes = implode( ', ', array_map( static fn( $k, $d ) => sprintf( '%s from "%s" to "%s"', $k, $d['from'], $d['to'] ), array_keys( $diff ), $diff ) );
		$summary = sprintf( 'Changed %s on the award "%s". It now shows as "%s"', $changes, self::award_title( $award ), self::award_title( $after ) );
		if ( self::award_year_twice( $after ) ) {
			$summary .= ' (the name still includes the year, so the year shows twice)';
		}
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview( $summary, $diff, $risk );
		}
		return self::write_award( (int) $award['id'], (string) $after['parent_name'], $summary, static fn( $db ) => $db->update_award( (int) $award['id'], $data ) );
	}

	public static function create_award( $in ) {
		$ok = self::check_awards();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$db   = self::awards_db();
		$year = trim( sanitize_text_field( (string) $in['year'] ) );
		$name = trim( sanitize_text_field( (string) $in['name'] ) );
		// The page puts the year in front, so keep it out of the name.
		$name = trim( (string) preg_replace( '/^' . preg_quote( $year, '/' ) . '[\s:\-–—]*/u', '', $name ) );
		if ( '' === $name || '' === $year ) {
			return new WP_Error( 'pp_agent_invalid', 'An award needs a name and a year.' );
		}
		$section  = trim( sanitize_text_field( (string) ( $in['section'] ?? '' ) ) );
		$existing = $db->get_distinct_parent_names();
		if ( '' === $section && count( $existing ) > 1 ) {
			return new WP_Error( 'pp_agent_ambiguous', 'Which awards section should it go in? This site has: ' . implode( ', ', $existing ) . '.' );
		}
		if ( '' === $section && 1 === count( $existing ) ) {
			$section = $existing[0];
		}
		foreach ( $existing as $p ) {
			if ( 0 === strcasecmp( $p, $section ) ) {
				$section = $p; // Same spelling as the shortcode's section.
			}
		}
		$data    = array(
			'name'        => $name,
			'year'        => $year,
			'parent_name' => $section,
			'icon_type'   => 'emoji',
			'icon_value'  => trim( (string) ( $in['icon'] ?? '' ) ) ?: '🏅',
		);
		$summary = sprintf( 'Created the award "%s %s"%s', $year, $name, '' !== $section ? sprintf( ' in "%s"', $section ) : '' );
		$risk    = array();
		if ( '' !== $section && ! in_array( $section, $existing, true ) ) {
			$risk[] = sprintf( 'starts a new awards section "%s", which no page shows until a [pp-awards parent="%s"] shortcode is added', $section, $section );
		}
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview(
				$summary,
				array(
					'award' => array(
						'from' => '(none)',
						'to'   => "$year $name",
					),
				),
				$risk
			);
		}
		$id = $db->create_award( $data );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$snap = self::store(
			array(
				'kind'     => 'award',
				'award_id' => (int) $id,
				'award'    => null,
				'players'  => array(),
				'user_id'  => get_current_user_id(),
				'created'  => time(),
			)
		);
		$result             = self::finish_award( $snap, (int) $id, $section, $summary );
		$result['award_id'] = (int) $id;
		return $result;
	}

	public static function add_award_player( $in ) {
		$ok = self::check_awards();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$db    = self::awards_db();
		$award = $db->get_award_by_id( (int) $in['award_id'] );
		if ( ! $award ) {
			return new WP_Error( 'pp_agent_not_found', 'There is no award with that id. Use puck-press/find-award.' );
		}
		if ( ! empty( $in['player_id'] ) ) {
			$team_id = (int) ( $in['team_id'] ?? 0 );
			$p       = $team_id ? self::player( $team_id, (string) $in['player_id'] ) : null;
			if ( ! $p ) {
				return new WP_Error( 'pp_agent_not_found', 'That player was not found. Use puck-press/find-player for team_id and player_id.' );
			}
			$data = array(
				'player_id'     => (string) $p['player_id'],
				'team_id'       => $team_id,
				'player_name'   => (string) $p['name'],
				'team_name'     => self::team_name( $team_id ),
				'position'      => (string) $p['pos'],
				'headshot_url'  => (string) $p['headshot_link'],
				'team_logo_url' => (string) $db->resolve_team_logo( $team_id ),
				'is_external'   => 0,
			);
		} else {
			$name = trim( sanitize_text_field( (string) ( $in['player_name'] ?? '' ) ) );
			if ( '' === $name ) {
				return new WP_Error( 'pp_agent_invalid', 'Give team_id and player_id for a player on this site\'s rosters, or player_name and team_name for a player from another team.' );
			}
			$data = array(
				'player_name' => $name,
				'team_name'   => trim( sanitize_text_field( (string) ( $in['team_name'] ?? '' ) ) ),
				'position'    => trim( sanitize_text_field( (string) ( $in['position'] ?? '' ) ) ),
				'is_external' => 1,
			);
		}
		$data['award_id']   = (int) $award['id'];
		$data['sort_order'] = $db->get_next_player_sort_order( (int) $award['id'] );
		$count              = count( $db->get_players_for_award( (int) $award['id'] ) );
		$summary            = sprintf( 'Added %s%s to the award "%s"', $data['player_name'], '' !== $data['team_name'] ? " ({$data['team_name']})" : '', self::award_title( $award ) );
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview(
				$summary,
				array(
					'players' => array(
						'from' => $count,
						'to'   => $count + 1,
					),
				)
			);
		}
		return self::write_award( (int) $award['id'], (string) $award['parent_name'], $summary, static fn( $db ) => $db->add_player( $data ) );
	}

	public static function remove_award_player( $in ) {
		$ok = self::check_awards();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$db    = self::awards_db();
		$award = $db->get_award_by_id( (int) $in['award_id'] );
		if ( ! $award ) {
			return new WP_Error( 'pp_agent_not_found', 'There is no award with that id. Use puck-press/find-award.' );
		}
		$apid = (int) $in['award_player_id'];
		$row  = null;
		foreach ( $db->get_players_for_award( (int) $award['id'] ) as $p ) {
			if ( (int) $p['id'] === $apid ) {
				$row = $p;
			}
		}
		if ( ! $row ) {
			return new WP_Error( 'pp_agent_not_found', 'That player is not on this award. Use puck-press/find-award for award_player_id.' );
		}
		$summary = sprintf( 'Removed %s%s from the award "%s"', $row['player_name'], $row['team_name'] ? " ({$row['team_name']})" : '', self::award_title( $award ) );
		if ( ! empty( $in['dry_run'] ) ) {
			return self::preview(
				$summary,
				array(
					'player' => array(
						'from' => 'on the award',
						'to'   => 'removed',
					),
				),
				array( 'removes a player from an award' )
			);
		}
		return self::write_award(
			(int) $award['id'],
			(string) $award['parent_name'],
			$summary,
			static fn( $db ) => $db->remove_player( $apid ) ? true : new WP_Error( 'pp_agent_failed', 'The player could not be removed.' )
		);
	}

	/** Snapshot the award, run $change, return the result with undo. */
	private static function write_award( int $award_id, string $section, string $summary, callable $change ) {
		$snap   = self::take_award_snapshot( $award_id );
		$result = $change( self::awards_db() );
		if ( is_wp_error( $result ) ) {
			delete_option( self::SNAP_PREFIX . $snap );
			return $result;
		}
		return self::finish_award( $snap, $award_id, $section, $summary );
	}

	private static function finish_award( string $snap, int $award_id, string $section, string $summary ): array {
		self::seal_snapshot( $snap );
		self::purge_caches();
		return array(
			'ok'         => true,
			'summary'    => $summary,
			'team_id'    => null,
			'scope'      => 'data',
			'object_ref' => "pp-award:$award_id",
			'view_url'   => self::awards_page_url( $section ),
			'undo'       => array(
				'ability' => self::NS . '/restore-snapshot',
				'input'   => array( 'snapshot' => $snap ),
			),
		);
	}

	/** The award row and its player rows, exactly as stored. */
	private static function award_state( int $award_id ): array {
		$db = self::awards_db();
		return array(
			'award'   => $db->get_award_by_id( $award_id ),
			'players' => $db->get_players_for_award( $award_id ),
		);
	}

	private static function take_award_snapshot( int $award_id ): string {
		return self::store(
			array(
				'kind'     => 'award',
				'award_id' => $award_id,
				'user_id'  => get_current_user_id(),
				'created'  => time(),
			) + self::award_state( $award_id )
		);
	}

	// ---------------------------------------------------------------------
	// Snapshots (undo)
	// ---------------------------------------------------------------------

	/** Table and key column of each snapshot kind. */
	private static function snap_table( string $kind ): string {
		global $wpdb;
		return $wpdb->prefix . ( 'game' === $kind ? 'pp_team_game_mods' : 'pp_team_player_mods' );
	}

	private static function mod_rows( string $kind, int $team_id, string $ext ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT team_id, external_id, edit_action, edit_data, created_at FROM ' . self::snap_table( $kind ) . ' WHERE team_id = %d AND external_id = %s ORDER BY id ASC', $team_id, $ext ),
			ARRAY_A
		);
		return (array) $rows;
	}

	private static function state_hash( array $snap ): string {
		if ( 'options' === $snap['kind'] ) {
			$state = array();
			foreach ( $snap['options'] as $name => $unused ) {
				$state[ $name ] = get_option( $name, null );
			}
		} elseif ( 'award' === $snap['kind'] ) {
			$state = self::award_state( (int) $snap['award_id'] );
		} else {
			$state = array_map( static fn( $r ) => array( $r['edit_action'], json_decode( (string) $r['edit_data'], true ) ), self::mod_rows( $snap['kind'], $snap['team_id'], $snap['ext'] ) );
		}
		return md5( (string) wp_json_encode( $state ) );
	}

	private static function store( array $snap ): string {
		$key = strtolower( wp_generate_password( 20, false, false ) );
		add_option( self::SNAP_PREFIX . $key, $snap, '', false );
		return $key;
	}

	private static function take_snapshot( string $kind, int $team_id, string $ext ): string {
		return self::store(
			array(
				'kind'    => $kind,
				'team_id' => $team_id,
				'ext'     => $ext,
				'rows'    => self::mod_rows( $kind, $team_id, $ext ),
				'user_id' => get_current_user_id(),
				'created' => time(),
			)
		);
	}

	private static function take_option_snapshot( string $type, int $group_id, array $names ): string {
		$options = array();
		foreach ( $names as $n ) {
			$options[ $n ] = get_option( $n, null );
		}
		return self::store(
			array(
				'kind'     => 'options',
				'group'    => $type,
				'group_id' => $group_id,
				'options'  => $options,
				'user_id'  => get_current_user_id(),
				'created'  => time(),
			)
		);
	}

	/** Records what things look like right after the change, for the undo conflict check. */
	private static function seal_snapshot( string $key ): void {
		$snap = get_option( self::SNAP_PREFIX . $key );
		if ( is_array( $snap ) ) {
			$snap['after'] = self::state_hash( $snap );
			update_option( self::SNAP_PREFIX . $key, $snap, false );
		}
	}

	public static function restore_snapshot( $in ) {
		$key  = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $in['snapshot'] ) );
		$snap = get_option( self::SNAP_PREFIX . $key );
		if ( ! is_array( $snap ) || empty( $snap['after'] ) ) {
			return new WP_Error( 'pp_agent_no_snapshot', 'The saved copy for this change is gone, so it cannot be undone automatically.' );
		}
		if ( 'options' === $snap['kind'] ) {
			$ok = self::check_group( $snap['group'], (int) $snap['group_id'] );
		} elseif ( 'award' === $snap['kind'] ) {
			$ok = self::check_awards();
		} else {
			$ok = self::check_team( (int) $snap['team_id'] );
		}
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( self::state_hash( $snap ) !== $snap['after'] ) {
			return new WP_Error( 'pp_agent_conflict', 'This was changed again after that edit. Undo the newer change first, or make the change you want directly.' );
		}

		self::load();
		if ( 'options' === $snap['kind'] ) {
			$redo = self::take_option_snapshot( $snap['group'], (int) $snap['group_id'], array_keys( $snap['options'] ) );
			foreach ( $snap['options'] as $name => $value ) {
				null === $value ? delete_option( $name ) : update_option( $name, $value );
			}
			self::purge_caches();
			$team_id = null;
			$ref     = "pp-{$snap['group']}:{$snap['group_id']}";
			$scope   = 'display';
		} elseif ( 'award' === $snap['kind'] ) {
			global $wpdb;
			$aid  = (int) $snap['award_id'];
			$redo = self::take_award_snapshot( $aid );
			$wpdb->delete( $wpdb->prefix . 'pp_award_players', array( 'award_id' => $aid ) );
			$wpdb->delete( $wpdb->prefix . 'pp_awards', array( 'id' => $aid ) );
			// Same ids as before, so shortcodes and links that name them keep working.
			if ( $snap['award'] && false === $wpdb->insert( $wpdb->prefix . 'pp_awards', $snap['award'] ) ) {
				delete_option( self::SNAP_PREFIX . $redo );
				return new WP_Error( 'pp_agent_failed', 'The award could not be put back: ' . $wpdb->last_error );
			}
			foreach ( (array) $snap['players'] as $row ) {
				$wpdb->insert( $wpdb->prefix . 'pp_award_players', $row );
			}
			self::purge_caches();
			$team_id = null;
			$ref     = "pp-award:$aid";
			$scope   = 'data';
		} else {
			global $wpdb;
			$team_id = (int) $snap['team_id'];
			$redo    = self::take_snapshot( $snap['kind'], $team_id, $snap['ext'] );
			$wpdb->delete(
				self::snap_table( $snap['kind'] ),
				array(
					'team_id'     => $team_id,
					'external_id' => $snap['ext'],
				)
			);
			foreach ( $snap['rows'] as $row ) {
				$row['updated_at'] = current_time( 'mysql' );
				$wpdb->insert( self::snap_table( $snap['kind'] ), $row );
			}
			if ( 'game' === $snap['kind'] ) {
				( new Puck_Press_Team_Source_Importer( $team_id ) )->rebuild_display_and_cascade();
			} else {
				( new Puck_Press_Team_Roster_Importer( $team_id ) )->rebuild_display_from_mods();
			}
			$ref   = "pp-{$snap['kind']}:$team_id:{$snap['ext']}";
			$scope = 'data';
		}
		self::seal_snapshot( $redo );
		delete_option( self::SNAP_PREFIX . $key );

		return array(
			'ok'         => true,
			'summary'    => 'Put it back the way it was',
			'team_id'    => $team_id,
			'scope'      => $scope,
			'object_ref' => $ref,
			'undo'       => array(
				'ability' => self::NS . '/restore-snapshot',
				'input'   => array( 'snapshot' => $redo ),
			),
		);
	}

	private static function purge_caches(): void {
		if ( class_exists( 'ET_Core_PageResource' ) && method_exists( 'ET_Core_PageResource', 'remove_static_resources' ) ) {
			ET_Core_PageResource::remove_static_resources( 'all', 'all' );
		}
		do_action( 'litespeed_purge_all' );
	}

	// ---------------------------------------------------------------------
	// Site Agent integration filters
	// ---------------------------------------------------------------------

	public static function shortcode_owners( $owners ): array {
		$owners   = (array) $owners;
		$owners[] = array(
			'prefix'      => 'pp-',
			'owner'       => self::NS,
			'label'       => 'Puck Press',
			'group_attrs' => array( 'schedule', 'roster', 'team', 'parent', 'award' ),
			'edit_with'   => array(
				'puck-press/find-player',
				'puck-press/update-player-fields',
				'puck-press/update-player-photo',
				'puck-press/find-game',
				'puck-press/update-game',
				'puck-press/get-display-settings',
				'puck-press/update-display',
				'puck-press/find-award',
				'puck-press/update-award',
				'puck-press/create-award',
				'puck-press/add-award-player',
				'puck-press/remove-award-player',
			),
		);
		return $owners;
	}

	public static function team_choices( $choices ): array {
		$choices = (array) $choices;
		foreach ( self::teams() as $t ) {
			$choices[ (int) $t['id'] ] = (string) $t['name'];
		}
		return $choices;
	}

	/** Pages Puck Press generated for a team belong to that team. */
	public static function page_team_ids( $ids, $post_id ): array {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			foreach ( self::teams() as $t ) {
				$pages = json_decode( (string) get_option( sprintf( 'pp_team_%d_divi_pages', (int) $t['id'] ), '' ), true );
				foreach ( is_array( $pages ) ? $pages : array() as $pid ) {
					$map[ (int) $pid ][] = (int) $t['id'];
				}
			}
		}
		return array_merge( (array) $ids, $map[ (int) $post_id ] ?? array() );
	}

	private static function words( string $text ): array {
		$w = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_filter( $w, static fn( $x ) => mb_strlen( $x ) > 1 || ctype_digit( $x ) ) );
	}

	/** 2 per query word found at the start of a word in $text. */
	private static function match_score( array $tokens, string $text ): float {
		$score = 0;
		$hay   = self::words( $text );
		foreach ( $tokens as $t ) {
			foreach ( $hay as $h ) {
				if ( 0 === strpos( $h, $t ) || ( mb_strlen( $t ) > 3 && 0 === strpos( $t, $h ) ) ) {
					$score += 2;
					break;
				}
			}
		}
		return $score;
	}

	private static function all_players( int $team_id = 0 ): array {
		global $wpdb;
		$t = "{$wpdb->prefix}pp_team_players_display";
		return (array) ( $team_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE team_id = %d", $team_id ), ARRAY_A )
			: $wpdb->get_results( "SELECT * FROM $t", ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function search( $hits, $query, $tokens, $user ): array {
		$hits = (array) $hits;
		if ( ! self::can_content() ) {
			return $hits;
		}
		$tokens = array_values( array_diff( array_map( 'strval', (array) $tokens ), self::SEARCH_NOISE ) );
		if ( ! $tokens ) {
			return $hits;
		}
		$numbers = array_filter( $tokens, 'ctype_digit' );
		$names   = array_values( array_diff( $tokens, $numbers ) );
		$wants_photo = (bool) preg_match( '/\b(head ?shot|photo|picture|image|pic)\b/i', (string) $query );

		foreach ( self::all_players() as $p ) {
			$score = $names ? self::match_score( $names, (string) $p['name'] ) : 0;
			if ( $numbers && in_array( (string) $p['number'], $numbers, true ) ) {
				$score += 1.5;
			}
			if ( $score <= 0 ) {
				continue;
			}
			$score += self::match_score( $names, self::team_name( (int) $p['team_id'] ) ) * 0.25;
			if ( $wants_photo ) {
				$score += 1;
			}
			$out    = self::player_out( $p );
			$hits[] = array(
				'score'     => $score,
				'what'      => sprintf( 'Player #%s %s on %s', $p['number'], $p['name'], $out['team'] ),
				'owner'     => self::NS,
				'team'      => $out['team'],
				'team_id'   => $out['team_id'],
				'ids'       => array(
					'team_id'   => $out['team_id'],
					'player_id' => $out['player_id'],
				),
				'current'   => array_intersect_key( $out, array_flip( array( 'number', 'pos', 'headshot' ) ) ),
				'edit_with' => $wants_photo ? array( 'puck-press/update-player-photo' ) : array( 'puck-press/update-player-fields', 'puck-press/update-player-photo', 'puck-press/hide-player' ),
				'you_can_edit' => $out['you_can_edit'],
			);
		}

		global $wpdb;
		$games = (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}pp_team_games_display", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$game_hits = array();
		foreach ( $games as $g ) {
			$score = $names ? self::match_score( $names, (string) $g['opponent_team_name'] . ' ' . $g['game_date_day'] ) : 0;
			if ( $score <= 0 ) {
				continue;
			}
			// Prefer games closest to today: the one people talk about.
			$days        = $g['game_timestamp'] ? abs( time() - strtotime( (string) $g['game_timestamp'] ) ) / DAY_IN_SECONDS : 365;
			$score      += max( 0, 1 - $days / 60 );
			$out         = self::game_out( $g );
			$game_hits[] = array(
				'score'     => $score * 0.9,
				'what'      => sprintf( 'Game: %s vs %s, %s %s', $out['team'], $out['opponent'], $out['day'], $out['score'] ? '(' . $out['score'] . ')' : '' ),
				'owner'     => self::NS,
				'team'      => $out['team'],
				'team_id'   => $out['team_id'],
				'ids'       => array(
					'team_id' => $out['team_id'],
					'game_id' => $out['game_id'],
				),
				'edit_with' => array( 'puck-press/update-game' ),
				'you_can_edit' => $out['you_can_edit'],
			);
		}
		usort( $game_hits, static fn( $a, $b ) => $b['score'] <=> $a['score'] );

		// Awards: match the title ("2026 First Team All-Conference"), not the
		// section, which usually repeats the team name.
		$award_word = (bool) preg_match( '/\b(awards?|all[- ]?(conference|rookie|star|league)|trophy|trophies|honou?rs?|mvp|of the year)\b/i', (string) $query );
		$award_hits = array();
		$can_awards = true === self::check_awards();
		foreach ( self::awards_db()->get_all_awards( null ) as $a ) {
			$score  = $names ? self::match_score( $names, (string) $a['name'] ) : 0;
			$score += in_array( (string) $a['year'], $numbers, true ) ? 1.5 : 0;
			if ( $score <= 0 && ! $award_word ) {
				continue;
			}
			$score       += $award_word ? 1.5 : 0;
			$award_hits[] = array(
				'score'        => $score,
				'what'         => sprintf( 'Award "%s"%s', self::award_title( $a ), $a['parent_name'] ? " in {$a['parent_name']}" : '' ) . ( self::award_year_twice( $a ) ? ' (its name repeats the year)' : '' ),
				'owner'        => self::NS,
				'team'         => null,
				'team_id'      => null,
				'ids'          => array( 'award_id' => (int) $a['id'] ),
				'edit_with'    => array( 'puck-press/update-award', 'puck-press/add-award-player', 'puck-press/remove-award-player' ),
				'you_can_edit' => $can_awards,
			);
		}
		usort( $award_hits, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
		return array_merge( $hits, array_slice( $game_hits, 0, 5 ), array_slice( $award_hits, 0, 5 ) );
	}

	public static function describe( $plugins, $user ): array {
		$plugins = (array) $plugins;
		if ( ! self::can_content() ) {
			return $plugins;
		}
		$plugins['puck_press'] = array(
			'what'   => 'Hockey data: teams, players, games, awards, and the schedule/roster displays embedded with [pp-*] shortcodes. Change it with puck-press tools, never by editing the page.',
			'teams'  => array_map(
				static fn( $t ) => array(
					'team_id'      => (int) $t['id'],
					'name'         => (string) $t['name'],
					'you_can_edit' => self::can_team( (int) $t['id'] ),
				),
				self::teams()
			),
			'groups' => self::list_groups()['groups'],
			'awards' => array(
				'sections'     => self::awards_db()->get_distinct_parent_names(),
				'count'        => count( self::awards_db()->get_all_awards( null ) ),
				'shown_as'     => 'Pages show each award as "year name" with its players, grouped by section ([pp-awards parent="Section"]). Use find-award.',
				'you_can_edit' => true === self::check_awards(),
			),
		);
		return $plugins;
	}

	public static function audit( $issues, $user ): array {
		$issues = (array) $issues;
		if ( ! self::can_content() ) {
			return $issues;
		}
		global $wpdb;
		foreach ( self::teams() as $t ) {
			$tid = (int) $t['id'];
			if ( ! self::can_team( $tid ) ) {
				continue;
			}
			$name = (string) $t['name'];

			$missing = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}pp_team_games_display WHERE team_id = %d AND target_score IS NULL AND opponent_score IS NULL AND game_timestamp IS NOT NULL AND game_timestamp < %s ORDER BY game_timestamp DESC LIMIT 10",
					$tid,
					wp_date( 'Y-m-d H:i:s', time() - 12 * HOUR_IN_SECONDS )
				),
				ARRAY_A
			);
			foreach ( $missing as $g ) {
				if ( preg_match( '/post|cancel|ppd|forfeit/i', (string) $g['game_status'] ) ) {
					continue;
				}
				$issues[] = array(
					'severity' => 'medium',
					'message'  => sprintf( '%s vs %s on %s has no score.', $name, $g['opponent_team_name'], $g['game_date_day'] ),
					'fix_with' => 'puck-press/update-game',
					'ids'      => array(
						'team_id' => $tid,
						'game_id' => (string) $g['game_id'],
					),
				);
			}

			$players = self::all_players( $tid );
			$by_name = array();
			$no_num  = array();
			$no_shot = 0;
			foreach ( $players as $p ) {
				$by_name[ mb_strtolower( trim( (string) $p['name'] ) ) ][] = $p;
				if ( '' === trim( (string) $p['number'] ) ) {
					$no_num[] = $p['name'];
				}
				if ( '' === trim( (string) $p['headshot_link'] ) ) {
					++$no_shot;
				}
			}
			foreach ( $by_name as $dupes ) {
				if ( count( $dupes ) > 1 ) {
					$issues[] = array(
						'severity' => 'medium',
						'message'  => sprintf( '%s is listed %d times on the %s roster.', $dupes[0]['name'], count( $dupes ), $name ),
						'fix_with' => 'puck-press/hide-player',
						'ids'      => array(
							'team_id'    => $tid,
							'player_ids' => array_column( $dupes, 'player_id' ),
						),
					);
				}
			}
			if ( $no_num ) {
				$issues[] = array(
					'severity' => 'low',
					'message'  => sprintf( '%d player(s) on %s have no jersey number: %s.', count( $no_num ), $name, implode( ', ', array_slice( $no_num, 0, 8 ) ) ),
					'fix_with' => 'puck-press/update-player-fields',
					'ids'      => array( 'team_id' => $tid ),
				);
			}
			if ( $no_shot ) {
				$issues[] = array(
					'severity' => 'low',
					'message'  => sprintf( '%d of %d players on %s have no headshot.', $no_shot, count( $players ), $name ),
					'fix_with' => 'puck-press/update-player-photo',
					'ids'      => array( 'team_id' => $tid ),
				);
			}
		}
		if ( true === self::check_awards() ) {
			foreach ( self::awards_db()->get_all_awards( null ) as $a ) {
				if ( self::award_year_twice( $a ) && $a['show_in_shortcode'] ) {
					$issues[] = array(
						'severity' => 'low',
						'message'  => sprintf( 'The award "%s" shows its year twice ("%s"), because the year is also in its name.', $a['name'], self::award_title( $a ) ),
						'fix_with' => 'puck-press/update-award',
						'ids'      => array( 'award_id' => (int) $a['id'] ),
					);
				}
			}
		}
		return $issues;
	}

	// ---------------------------------------------------------------------
	// Small helpers
	// ---------------------------------------------------------------------

	private static function field_label( string $k ): string {
		$labels = array(
			'number'            => 'number',
			'pos'               => 'position',
			'ht'                => 'height',
			'wt'                => 'weight',
			'last_team'         => 'last team',
			'year_in_school'    => 'year',
			'game_date'         => 'date',
			'game_time'         => 'time',
			'home_or_away'      => 'home/away',
			'game_status'       => 'status',
			'target_score'      => 'our score',
			'opponent_score'    => 'opponent score',
			'promo_header'      => 'promo title',
			'promo_text'        => 'promo text',
			'promo_img_url'     => 'promo image',
			'promo_ticket_link' => 'ticket link',
			'post_link'         => 'recap link',
		);
		return $labels[ $k ] ?? str_replace( '_', ' ', $k );
	}

	/** The team's roster page if Puck Press made one, else the home page. */
	private static function roster_url( int $team_id, string $pid ): string {
		$pages = json_decode( (string) get_option( sprintf( 'pp_team_%d_divi_pages', $team_id ), '' ), true );
		if ( is_array( $pages ) && ! empty( $pages['roster'] ) ) {
			return (string) get_permalink( (int) $pages['roster'] );
		}
		return home_url( '/' );
	}
}

Puck_Press_Agent::init();
