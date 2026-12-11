<?php
/**
 * VIES heartbeat that checks the service through the WordPress HTTP API.
 *
 * The heartbeat bundled in dragonbe/vies only accepts the exact status lines
 * "HTTP/1.1 200 OK" and "HTTP/1.1 307 ...". The VIES server answers its
 * HTTP/1.0 request with "HTTP/1.0 200 OK", so the library reports the service
 * as down even when it works, and every VAT number was accepted unchecked.
 *
 * @package    Connect Ecommerce
 * @author     David Perez <david@close.technology>
 * @copyright  2025 Close Technology
 * @version    1.0.0
 */

namespace CLOSE\ConnectEcommerce\Helpers;

defined( 'ABSPATH' ) || exit;

use DragonBe\Vies\HeartBeat;

/**
 * Heartbeat based on the HTTP status code.
 */
class Vies_HeartBeat extends HeartBeat {

	/**
	 * Whether the VIES service answers.
	 *
	 * @return bool
	 */
	public function isAlive(): bool {
		// Keep the library testing switch working.
		if ( true === static::$testingEnabled ) {
			return static::$testingServiceIsUp;
		}

		$response = wp_remote_head(
			'https://' . $this->getHost() . (string) $this->getPath(),
			array( 'timeout' => $this->getTimeout() )
		);

		if ( is_wp_error( $response ) ) {
			VAT::log_error( 'VIES heartbeat failed: ' . $response->get_error_message() );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			VAT::log_error( 'VIES heartbeat failed: HTTP ' . $code );
			return false;
		}

		return true;
	}
}
