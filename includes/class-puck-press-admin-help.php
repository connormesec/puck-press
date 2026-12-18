<?php
/**
 * Help text helpers for the admin UI: tooltip attributes and the
 * "how often does imported data update" wording.
 *
 * Tooltips are rendered by the delegated [data-pp-tip] handler in
 * admin/js/puck-press-admin-shared.js.
 *
 * @package Puck_Press
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Puck_Press_Admin_Help {

	/**
	 * Tooltip attributes, with a leading space, ready to drop into a tag.
	 *
	 * @param string $text  Plain-text tooltip.
	 * @param bool   $label Also set aria-label (use for icon-only buttons).
	 */
	public static function tip( string $text, bool $label = false ): string {
		$attr = ' data-pp-tip="' . esc_attr( $text ) . '"';
		if ( $label ) {
			$attr .= ' aria-label="' . esc_attr( $text ) . '"';
		}
		return $attr;
	}

	/**
	 * Whether the automatic import (cron) is turned on.
	 */
	public static function auto_refresh_enabled(): bool {
		return (bool) get_option( 'puck_press_cron_enabled', true );
	}

	/**
	 * The schedule's display name, e.g. "Twice Daily". Empty when automatic updates are off.
	 */
	public static function refresh_label(): string {
		if ( ! self::auto_refresh_enabled() ) {
			return '';
		}
		$key       = (string) get_option( 'puck_press_cron_schedule', 'twicedaily' );
		$schedules = wp_get_schedules();
		return isset( $schedules[ $key ]['display'] ) ? (string) $schedules[ $key ]['display'] : '';
	}

	/**
	 * Verb phrase for imported data, e.g. "update automatically (Twice Daily)".
	 */
	public static function refresh_phrase(): string {
		if ( ! self::auto_refresh_enabled() ) {
			return 'only update when an admin refreshes them (automatic updates are off)';
		}
		$label = self::refresh_label();
		return $label ? 'update automatically (' . $label . ')' : 'update automatically';
	}

	/**
	 * The blue note at the top of the Games / Players cards.
	 *
	 * @param string $noun   'games' or 'players'.
	 * @param string $origin Where imported rows come from, e.g. 'your league schedule'.
	 * @param string $edits  Example edits, e.g. 'scores, times, promos'.
	 */
	public static function render_card_note( string $noun, string $origin, string $edits ): string {
		ob_start();
		?>
		<div class="pp-help-note" role="note">
			<p>
				<strong>Imported <?php echo esc_html( $noun ); ?></strong>
				come from <?php echo esc_html( $origin ); ?> and <?php echo esc_html( self::refresh_phrase() ); ?>.
				Anything you edit (<?php echo esc_html( $edits ); ?>) stays in place after each update.
				<strong>Manual <?php echo esc_html( $noun ); ?></strong> are ones you added; they only change when you edit them.
			</p>
			<p class="pp-help-legend">
				<span class="pp-tag pp-tag-regular-season">League</span> imported
				<span class="pp-tag pp-tag-manual">Manual</span> added by you
				<span class="pp-legend-chip pp-cell-overridden">Yellow cell</span> edited by you
				<span class="pp-legend-chip pp-legend-deleted">Crossed out</span> hidden from the website (can be restored)
			</p>
		</div>
		<?php
		return ob_get_clean();
	}
}
