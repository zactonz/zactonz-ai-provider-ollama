<?php
/**
 * Plugin bootstrap initializer.
 *
 * @package Zactonz\AiProviderForOllama
 */

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Zactonz\AiProviderForOllama\Diagnostics\OllamaSiteHealth;
use Zactonz\AiProviderForOllama\Http\OllamaRequestScope;
use Zactonz\AiProviderForOllama\Provider\OllamaProvider;
use Zactonz\AiProviderForOllama\Settings\OllamaSettings;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;

/**
 * Plugin class.
 *
 * @since 1.0.0
 */
class Plugin {

	/**
	 * Initializes the plugin.
	 *
	 * @since 1.0.0
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_provider' ), 5 );
		add_action( 'init', array( $this, 'register_fallback_auth' ), 21 );
		add_action( 'init', array( $this, 'initialize_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ZCTZ_OLLAMA_AI_CONNECTOR_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );

		( new OllamaRequestScope() )->init();
		( new OllamaSiteHealth() )->init();
	}

	/**
	 * Registers the Ollama provider with the AI Client.
	 *
	 * @since 1.0.0
	 */
	public function register_provider(): void {
		if ( ! class_exists( AiClient::class ) ) {
			return;
		}

		$registry = AiClient::defaultRegistry();

		if ( $registry->hasProvider( 'ollama' ) ) {
			return;
		}

		$registry->registerProvider( OllamaProvider::class );
	}

	/**
	 * Registers fallback authentication for the Ollama provider.
	 *
	 * Core wires Connector screen credentials at init priority 20. Run after that
	 * so the active Zactonz Cloud/self-hosted mode is the source of truth.
	 *
	 * @since 1.0.0
	 */
	public function register_fallback_auth(): void {
		if ( ! class_exists( AiClient::class ) ) {
			return;
		}

		$registry = AiClient::defaultRegistry();

		if ( ! $registry->hasProvider( 'ollama' ) ) {
			return;
		}

		$registry->setProviderRequestAuthentication(
			'ollama',
			new ApiKeyRequestAuthentication( OllamaSettings::get_active_api_key() )
		);
	}

	/**
	 * Initializes the Ollama settings.
	 *
	 * @since 1.0.0
	 */
	public function initialize_settings(): void {
		$settings = new OllamaSettings();
		$settings->init();
	}

	/**
	 * Adds action links to the plugin list table.
	 *
	 * This adds "Settings" link to the plugin's action links
	 * on the Plugins page.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string> $links Existing action links.
	 * @return array<string> Modified action links.
	 */
	public function plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%1$s">%2$s</a>',
			admin_url( 'options-general.php?page=zactonz-ai-provider-ollama' ),
			esc_html__( 'Settings', 'zactonz-ai-provider-ollama' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}
}
