<?php

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use Zactonz\AiProviderForOllama\Models\OllamaTextGenerationModel;
use Zactonz\AiProviderForOllama\Tests\Support\FakeHttpTransporter;
use Zactonz\AiProviderForOllama\Tests\Support\PassthroughAuthentication;

/**
 * What an ordinary, non-streamed answer returns, and which level is asked for.
 */
class ThinkingTextTest extends TestCase {
	/** @var FakeHttpTransporter */
	private $transport;

	/**
	 * @dataProvider messages
	 */
	public function test_thinking_is_returned_apart_from_the_answer( array $message, array $expected ): void {
		$parts = array();
		foreach ( $this->generate( $message )->toMessage()->getParts() as $part ) {
			$parts[] = array( $part->getChannel()->isThought(), $part->getText() );
		}

		$this->assertSame( $expected, $parts );
	}

	public function messages(): array {
		$answer = array( false, 'Twelve.' );
		return array(
			'as Ollama sends it' => array( array( 'content' => 'Twelve.', 'reasoning' => 'Seven and five.' ), array( array( true, 'Seven and five.' ), $answer ) ),
			'the other name'     => array( array( 'content' => 'Twelve.', 'reasoning_content' => 'Seven and five.' ), array( array( true, 'Seven and five.' ), $answer ) ),
			'no thinking'        => array( array( 'content' => 'Twelve.' ), array( $answer ) ),
			'empty thinking'     => array( array( 'content' => 'Twelve.', 'reasoning' => '' ), array( $answer ) ),
			'not text'           => array( array( 'content' => 'Twelve.', 'reasoning' => array( 'x' ) ), array( $answer ) ),
		);
	}

	public function test_a_models_own_level_is_sent_for_the_default_model_only(): void {
		$this->generate( array( 'content' => 'ok' ), 'xhigh' );
		$this->assertSame( 'xhigh', $this->transport->requests[0]->getData()['reasoning_effort'] );

		$this->generate( array( 'content' => 'ok' ), 'default' );
		$this->assertArrayNotHasKey( 'reasoning_effort', $this->transport->requests[0]->getData() );

		$this->generate( array( 'content' => 'ok' ), 'xhigh', 'another-model' );
		$this->assertArrayNotHasKey( 'reasoning_effort', $this->transport->requests[0]->getData() );
	}

	private function generate( array $message, string $thinking = 'default', string $default_model = 'qwen3' ) {
		putenv( 'OLLAMA_HOST' );
		$GLOBALS['zctz_test_options'] = array(
			'zctz_ollama_ai_connector_settings' => array(
				'connection_type' => 'self_hosted',
				'model_text'      => $default_model,
				'thinking'        => $thinking,
			),
		);
		$body                         = array( 'id' => 'one', 'choices' => array( array( 'index' => 0, 'message' => array( 'role' => 'assistant' ) + $message, 'finish_reason' => 'stop' ) ) );
		$this->transport              = new FakeHttpTransporter( array( new Response( 200, array( 'Content-Type' => 'application/json' ), json_encode( $body ) ) ) );
		$model                        = new OllamaTextGenerationModel(
			new ModelMetadata( 'qwen3', 'qwen3', array( CapabilityEnum::textGeneration() ), array() ),
			new ProviderMetadata( 'ollama', 'Ollama', ProviderTypeEnum::client() )
		);
		$model->setHttpTransporter( $this->transport );
		$model->setRequestAuthentication( new PassthroughAuthentication() );

		return $model->generateTextResult( array( new UserMessage( array( new MessagePart( 'What is 7 plus 5?' ) ) ) ) );
	}
}
