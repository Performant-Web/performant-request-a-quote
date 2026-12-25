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
	/** @return array<string,string> */
	public function get_variation_attributes(): array { return array(); }
	/** @param string|string[] $type */
	public function is_type( $type ): bool { return false; }
	/** @return mixed */
	public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) { return ''; }
	/** @return int[] */
	public function get_category_ids( string $context = 'view' ): array { return array(); }
	public function get_permalink(): string { return ''; }
	/** @param mixed $value */
	public function update_meta_data( string $key, $value, int $meta_id = 0 ): void {}
	public function delete_meta_data( string $key ): void {}
	public function is_in_stock(): bool { return true; }
	public function has_enough_stock( int $quantity ): bool { return true; }
	public function needs_shipping(): bool { return true; }
	/** @return array<string,mixed> */
	public function get_attributes( string $context = 'view' ): array { return array(); }
	public function get_price( string $context = 'view' ): string { return ''; }
	public function managing_stock(): bool { return false; }
	public function get_stock_quantity( string $context = 'view' ): ?int { return null; }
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

class WC_Settings_API {
	/** @var string */
	public $id = '';
	/** @var array<string,mixed> */
	public $form_fields = array();
	/** @return mixed */
	public function get_option( string $key, $empty_value = null ) { return ''; }
}

class WC_Email extends WC_Settings_API {
	/** @var string */
	public $title = '';
	/** @var string */
	public $description = '';
	/** @var string */
	public $template_html = '';
	/** @var string */
	public $template_plain = '';
	/** @var string */
	public $template_base = '';
	/** @var string */
	public $recipient = '';
	/** @var bool */
	public $customer_email = false;
	/** @var bool */
	public $manual = false;
	/** @var array<string,string> */
	public $placeholders = array();
	/** @var mixed */
	public $object;
	public function __construct() {}
	public function is_enabled(): bool { return false; }
	public function get_recipient(): string { return ''; }
	public function get_subject(): string { return ''; }
	public function get_heading(): string { return ''; }
	public function get_content(): string { return ''; }
	public function get_headers(): string { return ''; }
	public function get_attachments(): array { return array(); }
	public function get_additional_content(): string { return ''; }
	public function get_email_type(): string { return ''; }
	public function setup_locale(): void {}
	public function restore_locale(): void {}
	/** @param string|string[] $to */
	public function send( $to, string $subject, string $message, string $headers, array $attachments ): bool { return false; }
}

class WC_Emails {
	/** @return array<string,WC_Email> */
	public function get_emails(): array { return array(); }
}

class WooCommerce {
	public function mailer(): WC_Emails { return new WC_Emails(); }
	public function shipping(): WC_Shipping { return new WC_Shipping(); }
	/** @var WC_Countries */
	public $countries;
}

class WC_Countries {
	public function get_base_country(): string { return ''; }
	/** @return array<string,string> */
	public function get_allowed_countries(): array { return array(); }
	/** @return array<string,array<string,mixed>> */
	public function get_address_fields( string $country = '', string $type = 'billing_' ): array { return array(); }
}

class WC_Validation {
	public static function is_postcode( string $postcode, string $country ): bool { return true; }
}

/**
 * @param array<string,mixed> $args
 * @param mixed               $value
 * @return string
 */
function woocommerce_form_field( string $key, array $args, $value = null ) { return ''; }

function WC(): WooCommerce { return new WooCommerce(); }

/**
 * @param float|string        $price
 * @param array<string,mixed> $args
 */
function wc_price( $price, array $args = array() ): string { return ''; }

/** @param array<string,mixed> $args */
function wc_get_template_html( string $template_name, array $args = array(), string $template_path = '', string $default_path = '' ): string { return ''; }

class WC_Shipping_Rate {
	public function get_cost(): string { return ''; }
}

class WC_Order_Item {
	/** @return mixed */
	public function get_total() { return 0; }
	/** @return mixed */
	public function get_subtotal() { return 0; }
	public function get_quantity(): int { return 0; }
	/** @return WC_Product|false */
	public function get_product() { return false; }
}

class WC_Order_Item_Product extends WC_Order_Item {
	public function set_product( WC_Product $product ): void {}
	public function set_quantity( int $value ): void {}
	/** @param array<string,string> $value */
	public function set_variation( array $value ): void {}
	/** @param mixed $value */
	public function set_subtotal( $value ): void {}
	/** @param mixed $value */
	public function set_total( $value ): void {}
}

class WC_Order_Item_Shipping extends WC_Order_Item {
	public function set_method_title( string $title ): void {}
	/** @param mixed $total */
	public function set_total( $total ): void {}
	public function set_shipping_rate( WC_Shipping_Rate $rate ): void {}
}

class WC_Order {
	public function get_id(): int { return 0; }
	public function set_currency( string $currency ): void {}
	public function set_prices_include_tax( bool $value ): void {}
	/** @param array<string,string> $address */
	public function set_address( array $address, string $type = 'billing' ): void {}
	/** @param array<string,mixed> $args */
	public function add_product( $product, int $qty = 1, array $args = array() ): int { return 0; }
	public function add_item( WC_Order_Item $item ): int|false { return 0; }
	/** @return WC_Order_Item[] */
	public function get_items( string $types = 'line_item' ): array { return array(); }
	public function calculate_totals( bool $and_taxes = true ): float { return 0.0; }
	/** @param mixed $value */
	public function update_meta_data( string $key, $value ): void {}
	public function save(): int { return 0; }
	/** @return mixed */
	public function get_meta( string $key = "", bool $single = true, string $context = "view" ) { return ""; }
	public function add_order_note( string $note ): int { return 0; }
	public function delete( bool $force = false ): bool { return true; }
	public function get_status(): string { return ''; }
	public function update_status( string $new_status, string $note = '' ): bool { return true; }
	public function get_checkout_payment_url(): string { return ''; }
	public function needs_payment(): bool { return false; }
	public function get_billing_email(): string { return ''; }
	public function get_edit_order_url(): string { return ''; }
	public function get_order_number(): string { return ''; }
}

function wc_add_notice( string $message, string $type = 'success' ): void {}

function wc_print_notice( string $message, string $type = 'success' ): void {}

/**
 * @param array<string,mixed> $args
 * @return WC_Order|WP_Error
 */
function wc_create_order( array $args = array() ) { return new WC_Order(); }

/** @return WC_Order|false */
function wc_get_order( $the_order = false ) { return false; }

/** @param array<string,mixed> $args */
function wc_get_price_excluding_tax( WC_Product $product, array $args = array() ): float { return 0.0; }

class WC_Shipping {
	/**
	 * @param array<string,mixed> $package
	 * @return array<string,mixed>
	 */
	public function calculate_shipping_for_package( array $package = array() ): array { return array(); }
}

/** @param array<string,mixed> $field */
function woocommerce_wp_checkbox( array $field ): void {}

/**
 * @param mixed      $number
 * @param int|false  $dp
 */
function wc_format_decimal( $number, $dp = false, bool $trim_zeros = false ): string { return ''; }

/** @param mixed $value */
function wc_format_localized_decimal( $value ): string { return ''; }

function wc_get_price_decimals(): int { return 2; }

/** @param WC_Product|array<string,string> $variation */
function wc_get_formatted_variation( $variation, bool $flat = false, bool $include_names = true, bool $skip_attributes_in_name = false ): string { return ''; }
