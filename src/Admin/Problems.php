<?php
/**
 * The problems we can detect on this site, each with its cause and a fix (SPEC §9, §14; design-guidance 14).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;

/**
 * Read by QuotesScreen, which prints them at the top of every tab. Nothing outside our screen shows them (design-guidance 6).
 */
class Problems {

	/**
	 * The problems now: each item is { key, cause, fix, guide }. An empty guide prints no "Learn more" link.
	 *
	 * @param int $row_cap Most quotes kept; tests use a small one.
	 * @return array<int,array{key: string, cause: string, fix: string, guide: string}>
	 */
	public static function detected( int $row_cap = Repository::ROW_CAP ): array {
		$state = Lifecycle::state();
		$items = array();
		if ( ! empty( $state['db_error'] ) ) {
			$items[] = self::item(
				'db_error',
				/* translators: %s: the database error. */
				sprintf( __( 'The quote tables could not be created or updated: %s.', 'performant-request-a-quote' ), rtrim( (string) $state['db_error'], '.' ) ),
				__( 'Deactivate and activate the plugin. If it happens again, copy the diagnostics and contact support.', 'performant-request-a-quote' )
			);
		} elseif ( ! Lifecycle::ready() ) {
			$items[] = self::item(
				'tables_missing',
				__( 'The quote tables are missing.', 'performant-request-a-quote' ),
				__( 'Deactivate and activate the plugin to create them.', 'performant-request-a-quote' )
			);
		}
		if ( ! empty( $state['full_since'] ) && Lifecycle::ready() ) {
			if ( ( new Repository( $row_cap ) )->count() >= $row_cap ) {
				$items[] = self::item(
					'full',
					sprintf(
						/* translators: %s: the row cap, e.g. 20,000. */
						__( 'Quote requests are being refused: the store holds %s quotes, the most this plugin keeps.', 'performant-request-a-quote' ),
						number_format_i18n( Repository::ROW_CAP )
					),
					__( 'Decline or close old quotes so the oldest closed ones can be removed, or lower the retention on the Settings tab.', 'performant-request-a-quote' )
				);
			} else {
				// Below the cap again: the refusal is over, so the notice goes with it.
				Lifecycle::set_state( 'full_since', null );
			}
		}
		return $items;
	}

	/**
	 * Remember that a request was refused at the cap, from the first refusal on (FormHandler calls this).
	 */
	public static function record_full(): void {
		if ( empty( Lifecycle::state()['full_since'] ) ) {
			Lifecycle::set_state( 'full_since', gmdate( 'Y-m-d H:i:s' ) );
		}
	}

	/**
	 * One problem. Guides are empty until the guide pages exist, so no link is printed yet.
	 *
	 * @param string $key   Stable key.
	 * @param string $cause What went wrong.
	 * @param string $fix   What to do.
	 * @return array{key: string, cause: string, fix: string, guide: string}
	 */
	private static function item( string $key, string $cause, string $fix ): array {
		return array(
			'key'   => $key,
			'cause' => $cause,
			'fix'   => $fix,
			'guide' => '',
		);
	}
}
