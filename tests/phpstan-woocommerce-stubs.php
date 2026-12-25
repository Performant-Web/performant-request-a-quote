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
	public function get_permalink(): string { return ''; }
	/** @return array<string,mixed> */
	public function get_attributes( string $context = 'view' ): array { return array(); }
}

class WC_Product_Variable extends WC_Product {
	/** @return int[] */
	public function get_children( string $context = 'view' ): array { return array(); }
	/** @return array<string,string[]> */
	public function get_variation_attributes(): array { return array(); }
}

class WC_Product_Variation extends WC_Product {}

/**
 * @param mixed $the_product
 * @return WC_Product|null|false
 */
function wc_get_product( $the_product = false ) { return false; }

/** @param WC_Product|false $product */
function wc_attribute_label( string $name, $product = false ): string { return ''; }

function get_woocommerce_currency(): string { return ''; }

function wc_prices_include_tax(): bool { return false; }
