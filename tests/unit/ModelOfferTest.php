<?php

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WordPress\AiClient\Providers\Http\DTO\Response;
use Zactonz\AiProviderForOllama\Metadata\OllamaModelMetadataDirectory;
use Zactonz\AiProviderForOllama\Tests\Support\FakeHttpTransporter;
use Zactonz\AiProviderForOllama\Tests\Support\PassthroughAuthentication;

/**
 * Which of the listed models WordPress is offered, and at what cost.
 */
class ModelOfferTest extends TestCase {
	/** @var FakeHttpTransporter */
	private $transport;

	protected function setUp(): void {
		putenv( 'OLLAMA_HOST' );
		$this->connect( 'self_hosted' );
	}

	public function test_a_model_that_does_not_write_text_is_not_offered_for_it(): void {
		$offered = $this->offered(
			array(
				'clef:27b'      => array( 'decision', 'vision' ),
				'phonon'        => array( 'speech' ),
				'transcriber'   => array( 'audio' ),
				'from-tomorrow' => array( 'something-new' ),
				'gemma4'        => array( 'completion', 'vision', 'audio' ),
			)
		);

		$this->assertSame( array( 'gemma4' ), array_keys( $offered ) );
	}

	public function test_listed_capabilities_cost_no_further_requests(): void {
		$this->connect( 'cloud' );
		$offered = $this->offered(
			array(
				'gpt-oss:20b' => array( 'completion', 'tools', 'thinking' ),
				'kimi-k3'     => array( 'vision', 'thinking', 'completion', 'tools' ),
			)
		);

		$this->assertCount( 2, $offered );
		$this->assertCount( 1, $this->transport->requests );
		$this->assertSame( 'https://ollama.com/api/tags', $this->transport->requests[0]->getUri() );
	}

	public function test_describing_listed_models_costs_no_further_requests(): void {
		$directory = $this->directory( $this->tags( array( 'qwen3' => array( 'completion', 'thinking' ) ) ) );
		$directory->listModelMetadata();
		$descriptor = $directory->getListedModelDescriptor( 'qwen3' );

		$this->assertTrue( $descriptor['features']['thinking'] );
		$this->assertTrue( $descriptor['features']['text'] );
		$this->assertCount( 1, $this->transport->requests );
	}

	public function test_an_older_ollama_is_asked_about_each_model(): void {
		$directory = $this->directory(
			array( 'models' => array( array( 'name' => 'clef' ), array( 'name' => 'qwen3' ) ) ),
			array( 'capabilities' => array( 'decision' ) ),
			array( 'capabilities' => array( 'completion' ) )
		);

		$this->assertSame( array( 'qwen3' ), $this->ids( $directory ) );
		$this->assertCount( 3, $this->transport->requests );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_image_models_are_offered_only_where_ollama_generates_images( array $version, bool $offered ): void {
		$directory = $this->directory(
			$this->tags(
				array(
					'x/z-image-turbo' => array( 'image' ),
					'x/flux2-klein'   => array( 'image' ),
					'qwen3'           => array( 'completion' ),
				)
			),
			$version
		);
		$expected  = $offered ? array( 'qwen3', 'x/flux2-klein', 'x/z-image-turbo' ) : array( 'qwen3' );

		$this->assertSame( $expected, $this->ids( $directory ) );
		$this->assertCount( 2, $this->transport->requests, 'The version is asked for once, however many image models there are.' );
	}

	public function versions(): array {
		return array(
			'last with images'     => array( array( 'version' => '0.32.5' ), true ),
			'first without images' => array( array( 'version' => '0.32.6' ), false ),
			'current'              => array( array( 'version' => '0.40.25' ), false ),
			'unreadable'           => array( array( 'unexpected' => true ), true ),
		);
	}

	public function test_the_version_is_not_asked_for_without_an_image_model(): void {
		$this->offered( array( 'qwen3' => array( 'completion' ) ) );

		$this->assertCount( 1, $this->transport->requests );
	}

	public function test_a_cloud_model_on_a_local_ollama_is_not_offered_for_structured_output(): void {
		$directory = $this->directory(
			array(
				'models' => array(
					array( 'name' => 'gemma4:cloud', 'remote_host' => 'https://ollama.com:443', 'capabilities' => array( 'completion' ) ),
					array( 'name' => 'gemma4:local', 'capabilities' => array( 'completion' ) ),
				),
			)
		);
		$schema    = array();
		foreach ( $directory->listModelMetadata() as $model ) {
			$schema[ $model->getId() ] = in_array( 'outputSchema', array_column( $model->toArray()['supportedOptions'], 'name' ), true );
		}

		$this->assertSame( array( 'gemma4:cloud' => false, 'gemma4:local' => true ), $schema );
	}

	public function test_an_ollama_without_models_lists_none(): void {
		$this->assertSame( array(), $this->ids( $this->directory( array( 'models' => null ) ) ) );
	}

	public function test_the_cached_list_belongs_to_the_settings_that_produced_it(): void {
		$key = function (): string {
			$method = new \ReflectionMethod( OllamaModelMetadataDirectory::class, 'getBaseCacheKey' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}
			return $method->invoke( new OllamaModelMetadataDirectory() );
		};

		$seen = array( $key() );
		$this->assertSame( $seen[0], $key() );

		$GLOBALS['zctz_test_options']['zctz_ollama_ai_connector_settings']['model_text'] = 'qwen3';
		$seen[] = $key();
		$GLOBALS['zctz_test_options']['zctz_ollama_ai_connector_settings']['host'] = 'http://10.0.0.7';
		$seen[] = $key();
		$this->connect( 'cloud' );
		$seen[] = $key();
		$this->connect( 'self_hosted' );
		putenv( 'OLLAMA_HOST=10.0.0.8' );
		$seen[] = $key();
		putenv( 'OLLAMA_HOST' );

		$this->assertCount( 5, array_unique( $seen ) );
	}

	/**
	 * @dataProvider thinking
	 */
	public function test_thinking_levels_are_the_models_own( $thinking, ?array $expected ): void {
		$directory = $this->directory(
			array(
				'capabilities' => array( 'completion', 'thinking' ),
				'thinking'     => $thinking,
			)
		);

		$this->assertSame( $expected, $directory->getModelDescriptor( 'model' )['thinkingLevels'] );
	}

	public function thinking(): array {
		return array(
			'named'         => array( array( 'values' => array( 'low', 'high', 'max' ), 'default' => 'max' ), array( 'low', 'high', 'max' ) ),
			'on and off'    => array( array( 'values' => array( false, true ), 'default' => true ), array( false, true ) ),
			'not reported'  => array( null, null ),
			'not a list'    => array( array( 'values' => 'low' ), null ),
			'unusable name' => array( array( 'values' => array( '<b>x</b>', 7, 'low' ) ), array( 'low' ) ),
		);
	}

	private function connect( string $mode ): void {
		$GLOBALS['zctz_test_options'] = array( 'zctz_ollama_ai_connector_settings' => array( 'connection_type' => $mode ) );
	}

	private function tags( array $models ): array {
		$entries = array();
		foreach ( $models as $name => $capabilities ) {
			$entries[] = array( 'name' => $name, 'capabilities' => $capabilities );
		}
		return array( 'models' => $entries );
	}

	private function offered( array $models ): array {
		$offered = array();
		foreach ( $this->directory( $this->tags( $models ) )->listModelMetadata() as $model ) {
			$offered[ $model->getId() ] = $model;
		}
		return $offered;
	}

	private function ids( OllamaModelMetadataDirectory $directory ): array {
		$ids = array();
		foreach ( $directory->listModelMetadata() as $model ) {
			$ids[] = $model->getId();
		}
		return $ids;
	}

	private function directory( array ...$bodies ): OllamaModelMetadataDirectory {
		$this->transport = new FakeHttpTransporter(
			array_map(
				static function ( array $body ): Response {
					return new Response( 200, array( 'Content-Type' => 'application/json' ), json_encode( $body ) );
				},
				$bodies
			)
		);
		$directory = new OllamaModelMetadataDirectory();
		$directory->setHttpTransporter( $this->transport );
		$directory->setRequestAuthentication( new PassthroughAuthentication() );
		return $directory;
	}
}
