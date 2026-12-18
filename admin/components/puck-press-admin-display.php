<?php
$pp_tabs = Puck_Press_Permissions::allowed_tabs();
$tab     = Puck_Press_Permissions::resolve_tab( $_GET['tab'] ?? 'teams' );
?>
<!-- Our admin page content should all be inside .wrap -->
<div class="wrap">
	<!-- Print the page title -->
	<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
	<!-- Tabs the current user may open -->
	<nav class="nav-tab-wrapper">
		<?php foreach ( $pp_tabs as $pp_tab_slug => $pp_tab_label ) : ?>
			<a href="?page=puck-press&tab=<?php echo esc_attr( $pp_tab_slug ); ?>"
				class="nav-tab<?php echo $tab === $pp_tab_slug ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $pp_tab_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<div class="tab-content">
		<?php
		switch ( $tab ) :
			case 'schedule':
				include plugin_dir_path( __DIR__ ) . 'components/schedule/schedule-admin-display.php';
				$schedule_admin_display = new Puck_Press_Schedule_Admin_Display();
				echo $schedule_admin_display->render();
				break;
			case 'roster':
				include plugin_dir_path( __DIR__ ) . 'components/roster/roster-admin-display.php';
				$roster_admin_display = new Puck_Press_Roster_Admin_Display();
				echo $roster_admin_display->render();
				break;
			case 'record':
				include plugin_dir_path( __DIR__ ) . 'components/record/record-admin-display.php';
				$record_admin_display = new Puck_Press_Record_Admin_Display();
				echo $record_admin_display->render();
				break;
			case 'stats':
				include plugin_dir_path( __DIR__ ) . 'components/stats/stats-admin-display.php';
				$stats_admin_display = new Puck_Press_Stats_Admin_Display();
				echo $stats_admin_display->render();
				break;
			case 'cron':
				include plugin_dir_path( __DIR__ ) . 'components/cron/cron-admin-display.php';
				$cron_admin_display = new Puck_Press_Cron_Admin_Display();
				echo $cron_admin_display->render();
				break;
			case 'game-summary':
				include_once plugin_dir_path( __DIR__ ) . 'components/game-summary-post/game-summary-display-post.php';
				$game_summary_display = new Puck_Press_Admin_Game_Summary_Post_Display();
				echo $game_summary_display->render();
				break;
			case 'insta-post':
				include_once plugin_dir_path( __DIR__ ) . 'components/insta-post-importer/instagram-post-admin-display.php';
				$insta_post_display = new Puck_Press_Admin_Instagram_Post_Importer_Display();
				echo $insta_post_display->render();
				break;
			case 'post-slider':
				include_once plugin_dir_path( __DIR__ ) . 'components/post-slider/post-slider-admin-display.php';
				$post_slider_display = new Puck_Press_Post_Slider_Admin_Display();
				echo $post_slider_display->render();
				break;
			case 'league-news':
				include_once plugin_dir_path( __DIR__ ) . 'components/league-news/league-news-admin-display.php';
				$league_news_display = new Puck_Press_League_News_Admin_Display();
				echo $league_news_display->render();
				break;
			case 'player-page':
				include plugin_dir_path( __DIR__ ) . 'components/player-page/player-page-admin-display.php';
				$player_page_display = new Puck_Press_Player_Page_Admin_Display();
				echo $player_page_display->render();
				break;
			case 'awards':
				include plugin_dir_path( __DIR__ ) . 'components/awards/awards-admin-display.php';
				$awards_admin_display = new Puck_Press_Awards_Admin_Display();
				echo $awards_admin_display->render();
				break;
			case 'archives':
				include plugin_dir_path( __DIR__ ) . 'components/archives/archives-admin-display.php';
				$archives_admin_display = new Puck_Press_Archives_Admin_Display();
				echo $archives_admin_display->render();
				break;
			case 'site-pulse':
				include_once plugin_dir_path( __DIR__ ) . 'components/site-pulse/site-pulse-admin-display.php';
				$site_pulse_display = new Puck_Press_Site_Pulse_Admin_Display();
				echo $site_pulse_display->render();
				break;
			case 'api':
				include_once plugin_dir_path( __DIR__ ) . 'components/api/api-admin-display.php';
				$api_display = new Puck_Press_Api_Admin_Display();
				echo $api_display->render();
				break;
			default:
				include plugin_dir_path( __DIR__ ) . 'components/teams/teams-admin-display.php';
				$teams_admin_display = new Puck_Press_Teams_Admin_Display();
				echo $teams_admin_display->render();
				break;
		endswitch;
		?>
	</div>
</div>