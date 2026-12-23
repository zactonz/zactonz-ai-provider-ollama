<?php
/**
 * Exceptions to WordPress's outbound request rules, for this connector's requests only.
 *
 * @package Zactonz\AiProviderForOllama\Http
 */

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Zactonz\AiProviderForOllama\Settings\OllamaSettings;

/**
 * Lets the connector reach a private Ollama address without opening it to anyone else.
 *
 * WordPress refuses "safe" requests to private addresses and unusual ports, which is
 * exactly where Ollama lives. The filters that lift that rule are shared by the whole
 * site: answering them for the Ollama host alone would also let any URL a visitor can
 * make another plugin fetch reach services on that machine. So they answer only while
 * the connector itself is sending, and only for the configured scheme, host and port.
 *
 * @since 1.3.0
 */
class OllamaRequestScope {

	/**
	 * Number of connector requests being sent right now.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Registers the request filters.
	 *
	 * @since 1.3.0
	 */
	public function init(): void {
		add_filter( 'http_request_host_is_external', array( $this, 'allow_host' ), 10, 3 );
		add_filter( 'http_allowed_safe_ports', array( $this, 'allow_port' ), 10, 3 );
	}

	/**
	 * Runs a callback that sends one of the connector's requests.
	 *
	 * @since 1.3.0
	 *
	 * @template T
	 * @param callable(): T $send Sends the request.
	 * @return T Whatever the callback returns.
	 */
	public static function run( callable $send ) {
		++self::$depth;

		try {
			return $send();
		} finally {
			--self::$depth;
		}
	}

	/**
	 * Allows a private address when it is the connector talking to its own endpoint.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $external Whether the host is already considered external.
	 * @param mixed $host     Requested host. Unused: the URL carries the port as well.
	 * @param mixed $url      Requested URL.
	 * @return bool Whether the request may proceed.
	 */
	public function allow_host( $external, $host = '', $url = '' ): bool {
		unset( $host );

		return (bool) $external || self::is_own_request( $url );
	}

	/**
	 * Allows the configured port when it is the connector talking to its own endpoint.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $ports Ports WordPress considers safe.
	 * @param mixed $host  Requested host. Unused: the URL carries the port as well.
	 * @param mixed $url   Requested URL.
	 * @return array<int|string, mixed> Allowed ports.
	 */
	public function allow_port( $ports, $host = '', $url = '' ): array {
		unset( $host );

		$ports = is_array( $ports ) ? $ports : array();
		$port  = self::is_own_request( $url ) ? wp_parse_url( OllamaSettings::get_host(), PHP_URL_PORT ) : null;

		if ( is_int( $port ) ) {
			$ports[] = $port;
		}

		return $ports;
	}

	/**
	 * Reports whether a URL is the configured endpoint, asked for by the connector.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $url Requested URL.
	 * @return bool True for the connector's own request.
	 */
	private static function is_own_request( $url ): bool {
		if ( 0 === self::$depth || ! is_string( $url ) ) {
			return false;
		}

		$origin = self::origin( $url );

		return '' !== $origin && self::origin( OllamaSettings::get_host() ) === $origin;
	}

	/**
	 * Reduces a URL to its scheme, host and port.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url URL to reduce.
	 * @return string Origin, or an empty string when the URL has no host.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] ?? 'http' );
		$port   = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}
}
