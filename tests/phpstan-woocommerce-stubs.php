<?php
/**
 * The few WooCommerce symbols our code uses, for PHPStan only (scanFiles: never loaded at runtime).
 * Signatures follow WooCommerce; add a symbol here when src/ starts using it.
 *
 * @package Performant\RequestAQuote
 */

// phpcs:disable

class WC_Product {
	public function get_id(): int { return 0; }
	public function get_name(): string { return ''; }
	public function get_status(): string { return ''; }
	public function get_type(): string { return ''; }
	public function get_parent_id(): int { return 0; }
	/** @param string|string[] $type */
	public function is_type( $type ): bool { return false; }
	/** @return mixed */
	public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) { return ''; }
	/** @return int[] */
	public function get_category_ids( string $context = 'view' ): array { return array(); }
}

class WC_Product_Variation extends WC_Product {}

/**
 * @param mixed $the_product
 * @return WC_Product|null|false
 */
function wc_get_product( $the_product = false ) { return false; }

function get_woocommerce_currency(): string { return ''; }

function wc_prices_include_tax(): bool { return false; }
