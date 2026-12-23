<?php
/**
 * Sends a class's AI Client requests through the connector's transporter.
 *
 * @package Zactonz\AiProviderForOllama\Http
 */

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;

/**
 * Trait for the models and the model directory, which all ask for a transporter the same way.
 *
 * @since 1.3.0
 */
trait OllamaTransporterTrait {

	/**
	 * Gets the transporter, marked as belonging to this connector.
	 *
	 * @since 1.3.0
	 *
	 * @return HttpTransporterInterface Transporter for Ollama requests.
	 */
	public function getHttpTransporter(): HttpTransporterInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides the AI Client's method.
		return new OllamaHttpTransporter( parent::getHttpTransporter() );
	}
}
