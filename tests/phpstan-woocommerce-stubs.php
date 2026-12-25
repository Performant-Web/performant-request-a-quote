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
}

function WC(): WooCommerce { return new WooCommerce(); }

/**
 * @param float|string        $price
 * @param array<string,mixed> $args
 */
function wc_price( $price, array $args = array() ): string { return ''; }

/** @param array<string,mixed> $args */
function wc_get_template_html( string $template_name, array $args = array(), string $template_path = '', string $default_path = '' ): string { return ''; }
