<?php
/**
 * Marks AI Client requests as the connector's own while they are sent.
 *
 * @package Zactonz\AiProviderForOllama\Http
 */

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;

/**
 * Wraps the AI Client's transporter so its requests run inside the request scope.
 *
 * @since 1.3.0
 */
class OllamaHttpTransporter implements HttpTransporterInterface {

	/**
	 * Transporter that does the sending.
	 *
	 * @since 1.3.0
	 * @var HttpTransporterInterface
	 */
	private $transporter;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param HttpTransporterInterface $transporter Transporter that does the sending.
	 */
	public function __construct( HttpTransporterInterface $transporter ) {
		$this->transporter = $transporter;
	}

	/**
	 * Sends a request.
	 *
	 * @since 1.3.0
	 *
	 * @param Request             $request Request to send.
	 * @param RequestOptions|null $options Transport options.
	 * @return Response Response received.
	 */
	public function send( Request $request, ?RequestOptions $options = null ): Response {
		return OllamaRequestScope::run(
			function () use ( $request, $options ): Response {
				return $this->transporter->send( $request, $options );
			}
		);
	}
}
