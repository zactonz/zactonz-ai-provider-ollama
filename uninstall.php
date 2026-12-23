<?php
/**
 * Removes the connector's stored options when the plugin is deleted.
 *
 * Deleting a plugin should take its credentials with it rather than leave a
 * usable key in the database. Ollama keeps one key per connection type, so both
 * are removed along with the settings and the option name the plugin used before
 * 1.1.0.
 *
 * @package Zactonz\AiProviderForOllama
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$zctz_ollama_options = array(
	'zctz_ollama_ai_connector_settings',
	'zactonz_ollama_ai_connector_settings',
	'zctz_ollama_ai_connector_cloud_api_key',
	'zctz_ollama_ai_connector_self_hosted_api_key',
	'connectors_ai_ollama_api_key',
);

/*
 * A network keeps these options once per site, and WordPress runs this file only for
 * the main one, so each site is visited in turn.
 */
$zctz_ollama_sites = is_multisite()
	? get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	)
	: array( 0 );

foreach ( $zctz_ollama_sites as $zctz_ollama_site ) {
	if ( 0 !== $zctz_ollama_site ) {
		switch_to_blog( (int) $zctz_ollama_site );
	}

	foreach ( $zctz_ollama_options as $zctz_ollama_option ) {
		delete_option( $zctz_ollama_option );
	}

	if ( 0 !== $zctz_ollama_site ) {
		restore_current_blog();
	}
}
