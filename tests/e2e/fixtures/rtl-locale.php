<?php
/**
 * Test-only: WordPress reads its text direction from the locale, and this makes it read "rtl", so
 * <html dir="rtl"> and is_rtl() are true (tests/e2e/rtl.spec.ts, F1). The dev image cannot download an RTL
 * language pack, so the spec switches this on instead of changing the site language.
 *
 * @package Performant\RequestAQuote
 */

add_filter(
	'gettext_with_context',
	static function ( $translation, $text, $context ) {
		return 'text direction' === $context && 'ltr' === $text ? 'rtl' : $translation;
	},
	10,
	3
);
