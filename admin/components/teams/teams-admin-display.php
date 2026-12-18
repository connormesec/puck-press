<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __DIR__ ) . '../../includes/teams/class-puck-press-teams-wpdb-utils.php';
require_once plugin_dir_path( __DIR__ ) . '../../includes/archive/class-puck-press-archive-manager.php';

class Puck_Press_Teams_Admin_Display {

    private array $teams;
    private int $active_team_id;
    private $pp_sched_data_sources;
    private $pp_sched_admin;
    private $roster_sources_card;
    private $players_table_card;
    private $standings_card;
    private bool $is_admin;

    public function __construct() {
        $this->is_admin       = Puck_Press_Permissions::is_admin_user();
        $teams_utils          = new Puck_Press_Teams_Wpdb_Utils();
        $this->teams          = $teams_utils->get_all_teams();
        $this->active_team_id = (int) get_option( 'pp_admin_active_team_id', 0 );
        $valid_team_ids       = array_column( $this->teams, 'id' );
        if ( ! empty( $valid_team_ids ) && ! in_array( (string) $this->active_team_id, $valid_team_ids, false ) ) {
            $this->active_team_id = (int) $valid_team_ids[0];
            update_option( 'pp_admin_active_team_id', $this->active_team_id );
        }

        $this->pp_sched_admin     = new Puck_Press_Teams_Admin_Games_Table_Card(
            array(
                'title'    => 'Games',
                'subtitle' => '0 games scheduled',
                'id'       => 'team-game-list',
            ),
            $this->active_team_id
        );
        $this->players_table_card = new Puck_Press_Teams_Admin_Players_Table_Card( $this->active_team_id );

        // Sources, standings and the rest of the team setup are admin-only.
        if ( $this->is_admin ) {
            $this->pp_sched_data_sources = new Puck_Press_Teams_Admin_Data_Sources_Card(
                array(
                    'title'    => 'Data Sources',
                    'subtitle' => 'Manage external data sources for games',
                    'id'       => 'data-sources-table',
                ),
                $this->active_team_id
            );
            $this->roster_sources_card   = new Puck_Press_Teams_Admin_Roster_Sources_Card( $this->active_team_id );
            $this->standings_card        = new Puck_Press_Teams_Admin_Standings_Card(
                array(
                    'title'    => 'Division Standings',
                    'subtitle' => 'League-wide standings for this team\'s division',
                    'id'       => 'standings',
                ),
                $this->active_team_id
            );
        }
    }

    public function render(): string {
        ob_start();
        ?>
        <div class="pp-container">
            <main class="pp-main">
                <div class="pp-section-header">
                    <div>
                        <?php if ( $this->is_admin ) : ?>
                            <h1 class="pp-section-title">Teams</h1>
                            <p class="pp-section-description">Manage your teams, their data sources, and schedule assignments.</p>
                        <?php else : ?>
                            <h1 class="pp-section-title">Games &amp; Players</h1>
                            <p class="pp-section-description">Edit games and players for the selected team.</p>
                        <?php endif; ?>
                    </div>

                    <?php if ( $this->is_admin ) : ?>
                    <div class="pp-flex-row">
                        <div class="pp-adv-button-container">
                            <button class="pp-button" id="pp-advancedBtn">
                                <svg class="pp-gear-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="3"></circle>
                                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                                </svg>
                                Advanced
                            </button>
                            <div class="pp-dropdown-menu" id="pp-advancedDropdown">
                                <div class="pp-dropdown-header">Archive</div>
                                <div class="pp-dropdown-item" id="pp-archive-all-teams-season-btn">📦 Archive a Season</div>
                                <div class="pp-dropdown-header">Database</div>
                                <div class="pp-dropdown-item" id="pp-audit-game-mods-btn">🧹 Audit &amp; Clean Game Edits</div>
                                <div class="pp-dropdown-item danger" id="pp-wipe-and-recreate-db-btn">Wipe &amp; Recreate Database</div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ( $this->is_admin ) : ?>
                    <?php echo Puck_Press_Season_Health::render_panel(); ?>
                <?php endif; ?>

                <?php echo $this->render_teams_section(); ?>

            </main>

            <?php if ( $this->is_admin ) : ?>
                <?php echo $this->render_add_team_modal(); ?>
                <?php echo $this->render_edit_team_modal(); ?>
                <?php echo $this->render_team_season_archive_modal(); ?>
                <?php
                include plugin_dir_path( __DIR__ ) . 'schedule/schedule-add-source-modal.php';
                $source_modal = new Puck_Press_Schedule_Add_Source_Modal( 'pp-add-source-modal' );
                echo $source_modal->render();
                ?>
            <?php endif; ?>
            <?php
            include plugin_dir_path( __DIR__ ) . 'schedule/schedule-edit-game-modal.php';
            include plugin_dir_path( __DIR__ ) . 'schedule/schedule-bulk-edit-modal.php';
            require_once plugin_dir_path( __DIR__ ) . 'schedule/schedule-add-game-modal.php';
            $add_game_modal = new Puck_Press_Schedule_Add_Game_Modal( 'pp-add-game-modal' );
            echo $add_game_modal->render();
            include plugin_dir_path( __DIR__ ) . 'roster/roster-bulk-edit-modal.php';
            ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_teams_section(): string {
        ob_start();
        $teams          = $this->teams;
        $active_team_id = $this->active_team_id;

        ?>
        <?php if ( $this->is_admin ) : ?>
        <!-- Teams list card -->
        <div class="pp-card" style="margin-bottom:16px;">
            <div class="pp-card-header">
                <div>
                    <h2 class="pp-card-title">Teams</h2>
                    <p class="pp-card-subtitle">Manage your teams</p>
                </div>
                <button class="pp-button pp-button-primary" id="pp-add-team-btn">+ Add Team</button>
            </div>
            <div class="pp-card-content">
                <?php if ( empty( $teams ) ) : ?>
                    <p style="color:#888;">No teams yet. Add your first team above.</p>
                <?php else : ?>
                    <table class="pp-table" id="pp-teams-list-table">
                        <thead class="pp-thead">
                            <tr>
                                <th class="pp-th">ID</th>
                                <th class="pp-th">Name</th>
                                <th class="pp-th">Slug</th>
                                <th class="pp-th">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $teams as $team ) : ?>
                                <tr data-team-id="<?php echo esc_attr( $team['id'] ); ?>"
                                    data-team-name="<?php echo esc_attr( $team['name'] ); ?>"
                                    data-team-slug="<?php echo esc_attr( $team['slug'] ); ?>">
                                    <td class="pp-td"><code><?php echo esc_html( $team['id'] ); ?></code></td>
                                    <td class="pp-td"><?php echo esc_html( $team['name'] ); ?></td>
                                    <td class="pp-td"><code><?php echo esc_html( $team['slug'] ); ?></code></td>
                                    <td class="pp-td">
                                        <button class="pp-button-icon pp-edit-team-btn" data-team-id="<?php echo esc_attr( $team['id'] ); ?>" title="Edit team">✏️</button>
                                        <button class="pp-button-icon pp-delete-team-btn" data-team-id="<?php echo esc_attr( $team['id'] ); ?>" title="Delete team">🗑️</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <?php elseif ( empty( $teams ) ) : ?>
        <div class="pp-card" style="margin-bottom:16px;">
            <div class="pp-card-content" style="padding:16px 24px;">
                <p style="color:#888;margin:0;">No teams have been set up yet. Ask a site administrator to add one.</p>
            </div>
        </div>
        <?php endif; ?>

        <?php if ( ! empty( $teams ) ) : ?>
        <!-- Active team selector -->
        <div class="pp-card" style="margin-bottom:16px;">
            <div class="pp-card-content" style="padding:16px 24px; display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                <label for="pp-team-selector"><strong>Editing team:</strong></label>
                <select id="pp-team-selector" class="pp-select"<?php echo Puck_Press_Admin_Help::tip( 'Choose which team\'s games and players you\'re editing.' ); ?>>
                    <?php foreach ( $teams as $team ) : ?>
                        <option value="<?php echo esc_attr( $team['id'] ); ?>"
                            <?php selected( (int) $team['id'], $active_team_id ); ?>>
                            <?php echo esc_html( $team['name'] ); ?> (<?php echo esc_html( $team['slug'] ); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ( $this->is_admin ) : ?>
                <button class="pp-button pp-button-secondary" id="pp-refresh-team-btn"<?php echo Puck_Press_Admin_Help::tip( 'Re-import this team\'s games and roster from its data sources right now, instead of waiting for the next automatic update. Your edits are kept.' ); ?> data-team-id="<?php echo esc_attr( $active_team_id ); ?>">
                    🔄 Refresh Team
                </button>
                <?php endif; ?>
            </div>
        </div>
        <input type="hidden" id="pp-active-team-id" value="<?php echo esc_attr( $active_team_id ); ?>">

        <?php if ( $this->is_admin ) : ?>
            <?php echo $this->pp_sched_data_sources->render(); ?>
        <?php endif; ?>
        <?php echo $this->pp_sched_admin->render(); ?>

        <h3 class="pp-section-header" style="margin: 24px 0 12px;">Roster</h3>
        <?php if ( $this->is_admin ) : ?>
            <?php echo $this->roster_sources_card->render(); ?>
        <?php endif; ?>
        <?php echo $this->players_table_card->render(); ?>

        <?php if ( $this->is_admin ) : ?>
            <h3 class="pp-section-header" style="margin: 24px 0 12px;">Division Standings</h3>
            <?php echo $this->standings_card->render(); ?>
        <?php endif; ?>

        <!-- Season archives moved to the Archives tab -->
        <?php endif; ?>

        <?php if ( $this->is_admin && ! empty( $teams ) ) : ?>
            <?php echo ( new Puck_Press_Teams_Admin_Pages_Card( $active_team_id ) )->render(); ?>
        <?php endif; ?>

        <?php
        return ob_get_clean();
    }

    private function render_add_team_modal(): string {
        ob_start();
        ?>
        <div id="pp-add-team-modal" class="pp-modal-overlay" style="display:none;">
            <div class="pp-modal">
                <div class="pp-modal-header">
                    <h2>Add Team</h2>
                    <button class="pp-modal-close" id="pp-add-team-modal-close">&times;</button>
                </div>
                <div class="pp-modal-body">
                    <div class="pp-form-group">
                        <label class="pp-form-label">Team Name</label>
                        <input type="text" id="pp-new-team-name" class="pp-form-input" placeholder="e.g. Eagles">
                    </div>
                    <div class="pp-form-group">
                        <label class="pp-form-label">Slug</label>
                        <input type="text" id="pp-new-team-slug" class="pp-form-input" placeholder="e.g. eagles">
                    </div>
                </div>
                <div class="pp-modal-footer">
                    <button class="pp-button" id="pp-add-team-modal-cancel">Cancel</button>
                    <button class="pp-button pp-button-primary" id="pp-add-team-modal-confirm">Create Team</button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_edit_team_modal(): string {
        ob_start();
        ?>
        <div id="pp-edit-team-modal" class="pp-modal-overlay" style="display:none;">
            <div class="pp-modal">
                <div class="pp-modal-header">
                    <h2>Edit Team</h2>
                    <button class="pp-modal-close" id="pp-edit-team-modal-close">&times;</button>
                </div>
                <div class="pp-modal-body">
                    <input type="hidden" id="pp-edit-team-id">
                    <div class="pp-form-group">
                        <label class="pp-form-label">Team Name</label>
                        <input type="text" id="pp-edit-team-name" class="pp-form-input" placeholder="e.g. Eagles">
                    </div>
                    <div class="pp-form-group">
                        <label class="pp-form-label">Slug</label>
                        <input type="text" id="pp-edit-team-slug" class="pp-form-input" placeholder="e.g. eagles">
                        <p style="font-size:0.8rem;color:#888;margin:4px 0 0;">Changing the slug will break any shortcodes using the old slug. Prefer team ID in shortcodes.</p>
                    </div>
                </div>
                <div class="pp-modal-footer">
                    <button class="pp-button" id="pp-edit-team-modal-cancel">Cancel</button>
                    <button class="pp-button pp-button-primary" id="pp-edit-team-modal-confirm">Save Changes</button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_team_season_archive_modal(): string {
        ob_start();
        ?>
        <div id="pp-team-archive-modal" class="pp-modal-overlay" style="display:none;">
            <div class="pp-modal">
                <div class="pp-modal-header">
                    <h2>Archive a Season</h2>
                    <button class="pp-modal-close" id="pp-team-archive-modal-close">&times;</button>
                </div>
                <div class="pp-modal-body">
                    <?php
                    $archived_manager = new Puck_Press_Archive_Manager();
                    $archived_keys    = array_column( $archived_manager->get_all_archives(), 'season_key' );
                    $current_year     = (int) gmdate( 'Y' );
                    $season_keys      = Puck_Press_Season::get_known_keys();
                    for ( $y = $current_year - 1; $y >= $current_year - 11; $y-- ) {
                        $season_keys[] = $y . '-' . ( $y + 1 );
                    }
                    $season_keys = array_values( array_unique( $season_keys ) );
                    rsort( $season_keys );

                    // Default to a season that is still live but no longer current,
                    // otherwise the season before the current one.
                    $health      = Puck_Press_Season::get_health_issues();
                    $current_key = Puck_Press_Season::get_current_key();
                    $default_key = $health['stale_live_seasons'][0]['season'] ?? '';
                    if ( $default_key === '' ) {
                        $start       = (int) substr( $current_key ?: ( ( $current_year - 1 ) . '-' . $current_year ), 0, 4 );
                        $default_key = $current_key !== '' ? ( $start - 1 ) . '-' . $start : $start . '-' . ( $start + 1 );
                    }
                    $teams = ( new Puck_Press_Teams_Wpdb_Utils() )->get_all_teams();
                    ?>
                    <div class="pp-form-group">
                        <label class="pp-form-label" for="pp-team-archive-season">Season</label>
                        <select id="pp-team-archive-season" class="pp-form-input" data-default="<?php echo esc_attr( $default_key ); ?>">
                            <?php foreach ( $season_keys as $key ) : ?>
                                <?php
                                $suffix = array();
                                if ( $key === $current_key ) {
                                    $suffix[] = 'current';
                                }
                                if ( in_array( $key, $archived_keys, true ) ) {
                                    $suffix[] = 'archived';
                                }
                                ?>
                                <option value="<?php echo esc_attr( $key ); ?>"<?php selected( $key, $default_key ); ?>><?php echo esc_html( $key . ( $suffix ? ' (' . implode( ', ', $suffix ) . ')' : '' ) ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="pp-form-help" style="font-size:0.8rem;color:#5f6368;margin:6px 0 0;">Only this season's data is archived. Teams that already have newer-season sources keep them.</p>
                    </div>
                    <div class="pp-form-group">
                        <label class="pp-form-label" for="pp-team-archive-team">Teams</label>
                        <select id="pp-team-archive-team" class="pp-form-input">
                            <option value="0">All teams</option>
                            <?php foreach ( $teams as $team ) : ?>
                                <option value="<?php echo (int) $team['id']; ?>"><?php echo esc_html( $team['name'] ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="pp-form-group">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" id="pp-team-archive-wipe-stats">
                            Also clear this season's live data after archiving
                        </label>
                    </div>
                </div>
                <div class="pp-modal-footer">
                    <button class="pp-button" id="pp-team-archive-modal-cancel">Cancel</button>
                    <button class="pp-button pp-button-primary" id="pp-team-archive-modal-confirm">Archive Season</button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}
