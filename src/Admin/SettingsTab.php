<?php
/**
 * WooCommerce → Quotes → Settings: the F9 settings, the quote page chooser and the §11 notice (SPEC §9, F9, §14).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Frontend\QuotePage;
use Performant\RequestAQuote\Settings;

/**
 * Prints the Settings tab for QuotesScreen and saves it through admin-post. process() holds the rules: it stores
 * nothing unless every value is valid, and then makes the quote page when the store asks for it.
 */
class SettingsTab {

	const ACTION = 'perfquote_settings';

	/**
	 * Hook the tab and its save.
	 */
	public static function register(): void {
		add_action( 'perfquote_settings_tab', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Each setting's label, as the tab shows it; the error notice names the field by it.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'button'           => __( 'Add to quote button', 'performant-request-a-quote' ),
			'quote_page'       => __( 'Quote page', 'performant-request-a-quote' ),
			'expiry_days'      => __( 'Quotes are valid for', 'performant-request-a-quote' ),
			'retention_months' => __( 'Delete quote requests after', 'performant-request-a-quote' ),
			'reminder_days'    => __( 'Reminder days before expiry', 'performant-request-a-quote' ),
			'shop_email'       => __( 'Send new requests to', 'performant-request-a-quote' ),
			'keep_data'        => __( 'Keep data when the plugin is deleted', 'performant-request-a-quote' ),
		);
	}

	/**
	 * The admin-post handler: capability, nonce, the save, a notice, back to the tab.
	 */
	public static function handle(): void {
		QuotesScreen::check_capability();
		check_admin_referer( self::ACTION );
		$result = self::process( wp_unslash( $_POST ) );
		set_transient( self::notice_key(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( QuotesScreen::url( array( 'tab' => 'settings' ) ), 303 );
		exit;
	}

	/**
	 * Save a posted form; make the quote page when asked, or when the button goes on every product with none.
	 *
	 * @param array<string,mixed> $post The unslashed form.
	 * @return array{ok:bool,message:string,page?:int,values?:array<string,mixed>}
	 */
	public static function process( array $post ): array {
		if ( ! current_user_can( QuotesScreen::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by WooCommerce.
			return array(
				'ok'      => false,
				'message' => __( 'Sorry, you are not allowed to change these settings.', 'performant-request-a-quote' ),
			);
		}
		// A key not posted keeps its value; the checkbox is the exception, as an unticked box is not posted.
		$input = array();
		foreach ( array_keys( Settings::DEFAULTS ) as $key ) {
			if ( isset( $post[ $key ] ) ) {
				$input[ $key ] = is_scalar( $post[ $key ] ) ? trim( (string) $post[ $key ] ) : '';
			}
		}
		$input['keep_data'] = ! empty( $input['keep_data'] );

		$saved = Settings::save( $input );
		if ( is_wp_error( $saved ) ) {
			$data  = (array) $saved->get_error_data();
			$label = self::labels()[ $data['field'] ?? '' ] ?? '';
			return array(
				'ok'      => false,
				/* translators: %s: the setting's label on the Settings tab. */
				'message' => sprintf( __( 'Check the value of “%s”. Nothing was saved.', 'performant-request-a-quote' ), $label ),
				'values'  => $input,
			);
		}

		$result = array(
			'ok'      => true,
			'message' => __( 'Settings saved.', 'performant-request-a-quote' ),
		);
		$create = ! empty( $post['create_page'] ) || ( 'all' === $saved['button'] && '' === Settings::quote_page_url() );
		if ( $create && '' === Settings::quote_page_url() ) {
			$page = QuotePage::ensure();
			if ( $page > 0 ) {
				$result['message'] .= ' ' . __( 'Created the Request a quote page.', 'performant-request-a-quote' );
				$result['page']     = $page;
			}
		}
		return $result;
	}

	/**
	 * The tab: the last save's notice, the §11 notice and the form.
	 */
	public static function render(): void {
		QuotesScreen::check_capability();
		$values = self::render_notices();
		self::render_unsupported_notice();
		$values = array_merge( Settings::all(), $values );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perfquote-settings">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::render_button_field( (string) $values['button'] );
		self::render_page_field( (int) $values['quote_page'] );
		self::render_number_field( 'expiry_days', $values['expiry_days'], 365, __( 'days', 'performant-request-a-quote' ) );
		self::render_number_field( 'retention_months', $values['retention_months'], 120, __( 'months of no change', 'performant-request-a-quote' ) );
		self::render_number_field( 'reminder_days', $values['reminder_days'], 30, __( 'days (0 turns reminders off)', 'performant-request-a-quote' ), 0 );
		self::render_email_field( (string) $values['shop_email'] );
		self::render_keep_field( ! empty( $values['keep_data'] ) );
		echo '</tbody></table>';
		submit_button( __( 'Save changes', 'performant-request-a-quote' ) );
		echo '</form>';
		Diagnostics::render();
	}

	/**
	 * Print the last save's notice, once; returns the values posted with a refused save, to show them again.
	 *
	 * @return array<string,mixed>
	 */
	private static function render_notices(): array {
		$notice = get_transient( self::notice_key() );
		delete_transient( self::notice_key() );
		if ( ! is_array( $notice ) || ! isset( $notice['message'] ) ) {
			return array();
		}
		$link = '';
		if ( ! empty( $notice['page'] ) ) {
			$link = ' <a href="' . esc_url( (string) get_permalink( (int) $notice['page'] ) ) . '">' . esc_html__( 'View the page', 'performant-request-a-quote' ) . '</a>';
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s%3$s</p></div>',
			empty( $notice['ok'] ) ? 'error' : 'success',
			esc_html( (string) $notice['message'] ),
			$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
		return isset( $notice['values'] ) && is_array( $notice['values'] ) ? array_intersect_key( $notice['values'], Settings::DEFAULTS ) : array();
	}

	/**
	 * SPEC §11: say on this tab only that subscription and composite products get no button.
	 */
	private static function render_unsupported_notice(): void {
		if ( class_exists( 'WC_Subscriptions' ) || class_exists( 'WC_Composite_Products' ) ) {
			echo '<div class="notice notice-info perfquote-unsupported"><p>' . esc_html__( "Subscription and composite products can't be quoted yet, so the Add to quote button is not shown on them.", 'performant-request-a-quote' ) . '</p></div>';
		}
	}

	/**
	 * Where the Add to quote button shows.
	 *
	 * @param string $current The chosen value.
	 */
	private static function render_button_field( string $current ): void {
		$choices = array(
			'quote_only' => __( 'Only on products marked Quote only', 'performant-request-a-quote' ),
			'all'        => __( 'On every product', 'performant-request-a-quote' ),
		);
		self::row_start( '', self::labels()['button'] );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html( self::labels()['button'] ) . '</legend>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<label><input type="radio" name="button" value="%1$s"%2$s /> %3$s</label><br />',
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset></td></tr>';
	}

	/**
	 * The quote page chooser, and a button to create the page when none is chosen.
	 *
	 * @param int $current The chosen page id.
	 */
	private static function render_page_field( int $current ): void {
		self::row_start( 'perfquote-quote-page', self::labels()['quote_page'] );
		$select = wp_dropdown_pages(
			array(
				'name'              => 'quote_page',
				'id'                => 'perfquote-quote-page',
				'selected'          => (int) $current,
				'show_option_none'  => esc_html__( '— Choose —', 'performant-request-a-quote' ),
				'option_none_value' => '0',
				'echo'              => 0,
			)
		);
		if ( '' === $select ) {
			// Core prints nothing when the site has no pages; keep the field so the form is the same.
			$select = '<select name="quote_page" id="perfquote-quote-page"><option value="0">' . esc_html__( '— Choose —', 'performant-request-a-quote' ) . '</option></select>';
		}
		echo $select; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core's escaped select, or ours above.
		if ( '' === Settings::quote_page_url() ) {
			echo ' <button type="submit" name="create_page" value="1" class="button">' . esc_html__( 'Create the quote page', 'performant-request-a-quote' ) . '</button>';
		}
		echo '</td></tr>';
	}

	/**
	 * A whole number from $min to $max with its unit.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Current value.
	 * @param int    $max   Highest allowed value.
	 * @param string $unit  The unit after the box.
	 * @param int    $min   Lowest allowed value; 0 where zero means off, so the browser does not block it.
	 */
	private static function render_number_field( string $key, $value, int $max, string $unit, int $min = 1 ): void {
		$id = 'perfquote-' . str_replace( '_', '-', $key );
		self::row_start( $id, self::labels()[ $key ] );
		printf(
			'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$d" max="%5$d" step="1" class="small-text" /> %6$s</td></tr>',
			esc_attr( $id ),
			esc_attr( $key ),
			esc_attr( (string) $value ),
			(int) $min,
			(int) $max,
			esc_html( $unit )
		);
	}

	/**
	 * The store's address for new requests; blank uses the admin email.
	 *
	 * @param string $value Current value.
	 */
	private static function render_email_field( string $value ): void {
		self::row_start( 'perfquote-shop-email', self::labels()['shop_email'] );
		printf(
			'<input type="email" id="perfquote-shop-email" name="shop_email" value="%1$s" placeholder="%2$s" class="regular-text" /><p class="description">%3$s</p></td></tr>',
			esc_attr( $value ),
			esc_attr( (string) get_option( 'admin_email' ) ),
			esc_html__( 'Leave blank to use the site admin email.', 'performant-request-a-quote' )
		);
	}

	/**
	 * Keep data on uninstall (§14).
	 *
	 * @param bool $checked Whether it is ticked.
	 */
	private static function render_keep_field( bool $checked ): void {
		self::row_start( '', self::labels()['keep_data'] );
		printf(
			'<label><input type="checkbox" id="perfquote-keep-data" name="keep_data" value="1"%1$s /> %2$s</label></td></tr>',
			checked( $checked, true, false ),
			esc_html__( 'Keep quotes and settings if the plugin is deleted', 'performant-request-a-quote' )
		);
	}

	/**
	 * Open a form-table row: the label cell and the value cell.
	 *
	 * @param string $input_id The input's id, or '' for a group.
	 * @param string $label    The label.
	 */
	private static function row_start( string $input_id, string $label ): void {
		$text = '' === $input_id ? esc_html( $label ) : '<label for="' . esc_attr( $input_id ) . '">' . esc_html( $label ) . '</label>';
		echo '<tr><th scope="row">' . $text . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * The current user's notice transient.
	 */
	private static function notice_key(): string {
		return 'perfquote_settings_notice_' . get_current_user_id();
	}
}
