<?php
/**
 * Plugin entry point.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Privacy\Handlers::register();
		Admin\Diagnostics::register();

		add_action(
			'rest_api_init',
			static function () {
				( new Request\FormHandler( new Quote\Repository(), new Request\SpamGuard() ) )->register_routes();
			}
		);

		// WooCommerce usually fires woocommerce_loaded before boot(); the hook covers a later load.
		if ( did_action( 'woocommerce_loaded' ) ) {
			self::register_woocommerce_parts();
		} else {
			add_action( 'woocommerce_loaded', array( self::class, 'register_woocommerce_parts' ) );
		}

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfquote_loaded' );
	}

	/**
	 * The components that need WooCommerce; the button only on the front end, the quote page everywhere (the block
	 * previews in the editor and the form posts to admin-post.php). The emails send from both.
	 */
	public static function register_woocommerce_parts(): void {
		Catalog\QuoteOnly::register();
		if ( is_admin() ) {
			Catalog\QuoteOnlyFields::register();
			Admin\QuotesScreen::register();
			Accept\QuoteDocument::register();
		}
		Mail\QuoteEmails::register();
		Order\ExpiryGuard::register();
		Mail\ExpiryReminders::register();
		if ( ! is_admin() ) {
			Frontend\ButtonAndList::register();
		}
		Frontend\QuotePage::register();
		Accept\AcceptPage::register();
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFQUOTE_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFQUOTE_FILE, true );
		}
	}
}
