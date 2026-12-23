<?php

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zactonz\AiProviderForOllama\Diagnostics\OllamaDiagnostics;
use Zactonz\AiProviderForOllama\Http\OllamaRequestScope;
use Zactonz\AiProviderForOllama\Provider\OllamaProvider;
use Zactonz\AiProviderForOllama\Provider\OllamaProviderAvailability;
use Zactonz\AiProviderForOllama\Settings\OllamaSettings;

/**
 * Where requests go, who may make them, and what counts as connected.
 */
class ConnectionTest extends TestCase {
	protected function setUp(): void {
		$this->reset( 'self_hosted' );
	}

	protected function tearDown(): void {
		putenv( 'OLLAMA_HOST' );
	}

	/**
	 * @dataProvider hosts
	 */
	public function test_ollama_host_is_read_the_way_ollama_reads_it( string $value, string $expected ): void {
		putenv( 'OLLAMA_HOST=' . $value );

		$this->assertSame( $expected, OllamaSettings::get_host() );
	}

	public function hosts(): array {
		return array(
			'host and port'       => array( '10.0.0.5:11500', 'http://10.0.0.5:11500' ),
			'bare address'        => array( '10.0.0.5', 'http://10.0.0.5:11434' ),
			'bare name'           => array( 'ollama', 'http://ollama:11434' ),
			'only a port'         => array( ':11500', 'http://127.0.0.1:11500' ),
			'listen everywhere'   => array( '0.0.0.0:11434', 'http://127.0.0.1:11434' ),
			'listen on IPv6'      => array( '::', 'http://[::1]:11434' ),
			'IPv6 with a port'    => array( '[fe80::1]:11500', 'http://[fe80::1]:11500' ),
			'URL as before'       => array( 'https://ai.example.test/', 'https://ai.example.test' ),
			'URL, port and path'  => array( 'http://ai.example.test:8080/ollama/', 'http://ai.example.test:8080/ollama' ),
			'surrounding space'   => array( '  10.0.0.5:11500  ', 'http://10.0.0.5:11500' ),
			'the Cloud'           => array( 'ollama.com', 'https://ollama.com' ),
			'other scheme'        => array( 'file:///etc/passwd', 'http://localhost:11434' ),
			'not an address'      => array( 'http://', 'http://localhost:11434' ),
		);
	}

	public function test_a_cloud_connection_never_goes_to_ollama_host(): void {
		$this->reset( 'cloud' );
		putenv( 'OLLAMA_HOST=http://10.0.0.5:11434' );

		$this->assertSame( 'https://ollama.com', OllamaSettings::get_host() );
		$this->assertSame( 'https://ollama.com/v1/chat/completions', OllamaProvider::url( '/v1/chat/completions' ) );
	}

	public function test_requests_and_checks_use_the_same_address(): void {
		putenv( 'OLLAMA_HOST=10.0.0.5:11500' );
		$this->queue( 200, array( 'models' => array() ) );
		OllamaSettings::verify_active_connection();

		$this->assertSame( 'http://10.0.0.5:11500/api/tags', $GLOBALS['zctz_test_http_requests'][0]['url'] );
		$this->assertSame( 'http://10.0.0.5:11500/api/tags', OllamaProvider::url( 'api/tags' ) );
	}

	public function test_nobody_else_is_let_through_to_the_ollama_machine(): void {
		$scope = new OllamaRequestScope();

		foreach ( array( 'http://localhost:11434/api/tags', 'http://localhost/server-status', 'http://localhost:8080/' ) as $url ) {
			$this->assertFalse( $scope->allow_host( false, 'localhost', $url ), $url );
			$this->assertSame( array( 80, 443, 8080 ), $scope->allow_port( array( 80, 443, 8080 ), 'localhost', $url ), $url );
		}
		$this->assertTrue( $scope->allow_host( true, 'localhost', 'http://localhost/' ), 'Another plugin\'s own permission stands.' );
	}

	public function test_the_connector_reaches_its_own_endpoint_and_nothing_beside_it(): void {
		$scope = new OllamaRequestScope();
		$seen  = OllamaRequestScope::run(
			static function () use ( $scope ): array {
				return array(
					'own'   => $scope->allow_host( false, 'localhost', 'http://LOCALHOST:11434/api/tags' ),
					'port'  => $scope->allow_port( array( 80 ), 'localhost', 'http://localhost:11434/api/tags' ),
					'other' => $scope->allow_host( false, 'localhost', 'http://localhost:6379/' ),
					'fake'  => $scope->allow_host( false, '10.0.0.9', 'http://10.0.0.9/?u=http://localhost:11434' ),
				);
			}
		);

		$this->assertSame( array( 'own' => true, 'port' => array( 80, 11434 ), 'other' => false, 'fake' => false ), $seen );
	}

	public function test_a_failed_request_closes_the_scope(): void {
		try {
			OllamaRequestScope::run(
				static function (): void {
					throw new \RuntimeException( 'refused' );
				}
			);
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'refused', $e->getMessage() );
		}

		$this->assertFalse( ( new OllamaRequestScope() )->allow_host( false, 'localhost', 'http://localhost:11434/' ) );
	}

	/**
	 * @dataProvider cloud_answers
	 */
	public function test_the_cloud_key_itself_is_checked( int $status, bool $accepted ): void {
		$this->reset( 'cloud' );
		$this->queue( $status, array() );
		$result = OllamaSettings::verify_active_connection();

		$this->assertSame( $accepted, true === $result );
		$this->assertStringStartsWith( 'https://ollama.com/api/usage', $GLOBALS['zctz_test_http_requests'][0]['url'] );
		$this->assertSame( 'Bearer a-cloud-key', $GLOBALS['zctz_test_http_requests'][0]['args']['headers']['Authorization'] );
	}

	public function cloud_answers(): array {
		return array(
			'accepted'            => array( 200, true ),
			'recognised, limited' => array( 403, true ),
			'rejected'            => array( 401, false ),
			'asked too often'     => array( 429, true ),
			'endpoint gone'       => array( 404, false ),
			'moved elsewhere'     => array( 302, false ),
			'request refused'     => array( 400, false ),
			'out of order'        => array( 503, false ),
		);
	}

	/**
	 * @dataProvider usability
	 */
	public function test_only_a_real_refusal_takes_the_connector_away( int $status, bool $usable ): void {
		$this->reset( 'cloud' );
		$this->queue( $status, array() );

		$this->assertSame( $usable, ( new OllamaProviderAvailability() )->isConfigured() );
	}

	public function usability(): array {
		return array(
			'accepted'      => array( 200, true ),
			'rejected'      => array( 401, false ),
			'endpoint gone' => array( 404, true ),
			'out of order'  => array( 503, true ),
		);
	}

	public function test_a_missing_or_unreachable_connection_is_not_offered(): void {
		$this->reset( 'cloud' );
		unset( $GLOBALS['zctz_test_options']['zctz_ollama_ai_connector_cloud_api_key'] );
		$this->assertFalse( ( new OllamaProviderAvailability() )->isConfigured(), 'No key.' );
		$this->assertCount( 0, $GLOBALS['zctz_test_http_requests'] );

		$this->reset( 'cloud' );
		$this->assertFalse( ( new OllamaProviderAvailability() )->isConfigured(), 'No answer at all.' );
	}

	public function test_diagnostics_do_not_call_a_rejected_cloud_key_connected(): void {
		$this->reset( 'cloud' );
		$this->queue( 200, array( 'models' => array( array( 'name' => 'kimi-k3' ) ) ) );
		$this->queue( 401, array( 'error' => 'invalid credentials' ) );
		$report = ( new OllamaDiagnostics() )->run();

		$this->assertFalse( $report['connected'] );
		$this->assertSame( 401, $report['httpStatus'] );
		$this->assertStringContainsString( 'rejected this API key', $report['error'] );
		$this->assertNull( $report['imageGeneration'] );
		$this->assertStringNotContainsString( 'a-cloud-key', (string) json_encode( $report ) );
	}

	public function test_diagnostics_say_whether_this_ollama_generates_images(): void {
		foreach ( array( '0.32.5' => true, '0.40.25' => false ) as $version => $expected ) {
			$this->queue( 200, array( 'models' => array() ) );
			$this->queue( 200, array( 'version' => $version ) );

			$this->assertSame( $expected, ( new OllamaDiagnostics() )->run()['imageGeneration'] );
		}
	}

	public function test_the_reachability_answer_is_remembered_per_connection(): void {
		$this->queue( 200, array( 'models' => array() ) );
		$availability = new OllamaProviderAvailability();

		$this->assertTrue( $availability->isConfigured() );
		$this->assertTrue( $availability->isConfigured() );
		$this->assertCount( 1, $GLOBALS['zctz_test_http_requests'] );

		$GLOBALS['zctz_test_options']['zctz_ollama_ai_connector_settings']['host'] = 'http://10.0.0.9';
		$this->assertFalse( $availability->isConfigured(), 'Another address needs its own answer.' );
	}

	/**
	 * @dataProvider thinking
	 */
	public function test_a_thinking_choice_is_kept_only_when_it_can_be_a_level( $submitted, string $stored ): void {
		$value = ( new OllamaSettings() )->sanitize_settings( array( 'connection_type' => 'self_hosted', 'thinking' => $submitted ) );

		$this->assertSame( $stored, $value['thinking'] );
	}

	public function thinking(): array {
		return array(
			'a level of its own'  => array( 'xhigh', 'xhigh' ),
			'from before 1.1.0'   => array( 'enabled', 'medium' ),
			'markup'              => array( '<script>', 'default' ),
			'line break'          => array( "low\nX", 'default' ),
			'too long'            => array( str_repeat( 'a', 33 ), 'default' ),
			'not a string'        => array( array( 'low' ), 'default' ),
			'empty'               => array( '', 'default' ),
		);
	}

	private function reset( string $mode ): void {
		putenv( 'OLLAMA_HOST' );
		$GLOBALS['zctz_test_options']        = array(
			'zctz_ollama_ai_connector_settings'      => array( 'connection_type' => $mode ),
			'zctz_ollama_ai_connector_cloud_api_key' => 'a-cloud-key',
		);
		$GLOBALS['zctz_test_http_responses'] = array();
		$GLOBALS['zctz_test_http_requests']  = array();
		$GLOBALS['zctz_test_transients']     = array();
		OllamaProviderAvailability::flush();
	}

	private function queue( int $status, array $body ): void {
		$GLOBALS['zctz_test_http_responses'][] = array(
			'response' => array( 'code' => $status ),
			'body'     => json_encode( $body ),
		);
	}
}
