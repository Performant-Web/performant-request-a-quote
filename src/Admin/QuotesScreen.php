<?php
/**
 * WooCommerce → Quotes: the menu, the tabs and the list (SPEC §9 Admin UI, F3).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;

/**
 * One submenu under WooCommerce with a Quotes and a Settings tab. Routes by the `tab` and `quote` query args; the
 * editor (QuoteEditor) and the Settings tab fill their routes through actions. Every entry point checks the capability first.
 */
class QuotesScreen {

	const SLUG = 'perfquote';

	/**
	 * The store capability WooCommerce registers; the gate for every quote screen (Must never 11).
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hook the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 60 );
		QuoteEditor::register();
		SettingsTab::register();
	}

	/**
	 * Add WooCommerce → Quotes.
	 */
	public static function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Quotes', 'performant-request-a-quote' ),
			__( 'Quotes', 'performant-request-a-quote' ),
			self::CAPABILITY, // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by WooCommerce.
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Stop with a 403 unless the user may manage quotes; called before any quote is read.
	 */
	public static function check_capability(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by WooCommerce.
			wp_die(
				esc_html__( 'Sorry, you are not allowed to manage quotes.', 'performant-request-a-quote' ),
				'',
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * The page: tabs, then the route's content.
	 */
	public static function render(): void {
		self::check_capability();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing; no state changes here.
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$quote = isset( $_GET['quote'] ) ? absint( $_GET['quote'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Quotes', 'performant-request-a-quote' ) . '</h1>';
		self::render_tabs( 'settings' === $tab ? 'settings' : 'quotes' );
		self::render_problems();
		if ( ! Lifecycle::ready() ) {
			echo '</div>';
			return;
		}
		if ( 'settings' === $tab ) {
			/**
			 * Prints the Settings tab.
			 */
			do_action( 'perfquote_settings_tab' );
		} elseif ( $quote ) {
			self::render_editor( $quote );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * The Quotes | Settings tabs.
	 *
	 * @param string $current The current tab.
	 */
	private static function render_tabs( string $current ): void {
		$tabs = array(
			'quotes'   => array( __( 'Quotes', 'performant-request-a-quote' ), self::url() ),
			'settings' => array( __( 'Settings', 'performant-request-a-quote' ), self::url( array( 'tab' => 'settings' ) ) ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => list( $label, $url ) ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $url ),
				$key === $current ? ' nav-tab-active' : '',
				$key === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * One notice per detected problem: cause, then fix, then a guide link only when there is a guide (design-guidance 14).
	 */
	private static function render_problems(): void {
		foreach ( Problems::detected() as $problem ) {
			$class = 'full' === $problem['key'] ? 'notice-warning' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $problem['cause'] . ' ' . $problem['fix'] ) . '</p>';
			if ( '' !== $problem['guide'] ) {
				echo '<p><a href="' . esc_url( $problem['guide'] ) . '">' . esc_html__( 'Learn more', 'performant-request-a-quote' ) . '</a></p>';
			}
			echo '</div>';
		}
	}

	/**
	 * The editor's route; QuoteEditor prints it. Unknown ids say so.
	 *
	 * @param int $id Quote id.
	 */
	private static function render_editor( int $id ): void {
		$quote = ( new Repository() )->get( $id );
		if ( null === $quote ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Quote not found.', 'performant-request-a-quote' ) . '</p></div>';
			return;
		}
		/**
		 * Prints the quote editor.
		 *
		 * @param array<string,mixed> $quote The quote.
		 */
		do_action( 'perfquote_quote_editor', $quote );
	}

	/**
	 * The list, or the empty state when there are no quotes at all (F3).
	 */
	private static function render_list(): void {
		$table = new QuotesListTable( new Repository() );
		$table->prepare_items();
		if ( $table->is_store_empty() ) {
			echo '<p class="perfquote-empty"><strong>' . esc_html__( 'No quote requests yet.', 'performant-request-a-quote' ) . '</strong></p>';
			echo '<p>' . esc_html( self::where_button_shows() ) . '</p>';
			return;
		}
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		$table->views();
		$table->search_box( __( 'Search quotes', 'performant-request-a-quote' ), 'perfquote-search' );
		$table->display();
		echo '</form>';
	}

	/**
	 * One sentence on where the Add to quote button appears, by the button setting.
	 */
	public static function where_button_shows(): string {
		if ( 'all' === Settings::get( 'button' ) ) {
			return __( 'The Add to quote button shows on every product.', 'performant-request-a-quote' );
		}
		return __( 'The Add to quote button shows on products marked Quote only (product → General tab, or a product category).', 'performant-request-a-quote' );
	}

	/**
	 * The screen's URL with extra query args.
	 *
	 * @param array<string,string|int> $args Query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'admin.php' ) );
	}
}
