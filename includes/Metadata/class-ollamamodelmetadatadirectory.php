<?php
/**
 * Ollama model metadata discovery.
 *
 * @package Zactonz\AiProviderForOllama\Metadata
 */

declare( strict_types=1 );

namespace Zactonz\AiProviderForOllama\Metadata;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Zactonz\AiProviderForOllama\Http\OllamaTransporterTrait;
use Zactonz\AiProviderForOllama\Provider\OllamaProvider;
use Zactonz\AiProviderForOllama\Settings\OllamaSettings;
use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModelMetadataDirectory;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * Class for the Ollama model metadata directory.
 *
 * @since 1.0.0
 *
 * @phpstan-type ShowResponseData array{
 *     capabilities?: list<string>,
 *     remote_host?: string,
 *     thinking?: array{values?: list<bool|string>, default?: bool|string},
 *     details?: array{family?: string, families?: list<string>, parameter_size?: string, quantization_level?: string, format?: string, context_length?: int},
 *     model_info?: array<string, mixed>
 * }
 */
class OllamaModelMetadataDirectory extends AbstractApiBasedModelMetadataDirectory {
	use OllamaTransporterTrait;

	/**
	 * First Ollama release without image generation.
	 *
	 * Ollama took the experimental feature out in this version and answers every
	 * image request with an error from then on, although a model pulled earlier
	 * still reports the capability.
	 *
	 * @since 1.3.0
	 * @link https://github.com/ollama/ollama/pull/16615
	 */
	private const IMAGE_GENERATION_REMOVED_IN = '0.32.6';

	/**
	 * How long a persistent object cache may keep the model list, in seconds.
	 *
	 * The AI Client's own limit is a day, which hides a newly pulled model for that long.
	 *
	 * @since 1.3.0
	 */
	private const MODEL_LIST_TTL = 3600;

	/**
	 * Listing entries that already say what the model can do, keyed by model ID.
	 *
	 * @since 1.3.0
	 * @var array<string, array<string, mixed>>
	 */
	private $listed_models = array();

	/**
	 * Whether the connected Ollama can generate images, once asked.
	 *
	 * @since 1.3.0
	 * @var bool|null
	 */
	private $image_generation_available = null;

	/**
	 * Request-local cache of /api/show responses.
	 *
	 * @since 1.1.0
	 * @var array<string, array<string, mixed>|null>
	 */
	private $model_details_cache = array();

	/**
	 * Returns Ollama-native capabilities for a model.
	 *
	 * @since 1.0.0
	 *
	 * @param string $model_name The model name.
	 * @return list<string> Ollama capabilities returned by /api/show.
	 */
	public function getModelCapabilities( string $model_name ): array {
		$details      = $this->fetchModelDetails( $model_name );
		$capabilities = null !== $details && isset( $details['capabilities'] ) && is_array( $details['capabilities'] )
			? $details['capabilities']
			: array();

		return array_values(
			array_filter(
				$capabilities,
				static function ( $capability ): bool {
					return is_string( $capability ) && '' !== $capability;
				}
			)
		);
	}

	/**
	 * Returns an administration-friendly model descriptor.
	 *
	 * Unlike ModelMetadata, this includes Ollama-native feature flags and model
	 * details that are useful for diagnostics and settings UI presentation.
	 *
	 * @since 1.1.0
	 *
	 * @param string $model_name Model identifier.
	 * @return array<string, mixed> Model descriptor.
	 */
	public function getModelDescriptor( string $model_name ): array {
		return $this->describeModel( $model_name, $this->fetchModelDetails( $model_name ) );
	}

	/**
	 * Returns a descriptor from the model list, without a request for the model itself.
	 *
	 * A settings screen describes every model at once, and asking for each one takes
	 * longer than anybody will wait on Ollama Cloud. What only the model's own details
	 * hold, its context length and thinking levels, may be missing here.
	 *
	 * @since 1.3.0
	 *
	 * @param string $model_name Model identifier.
	 * @return array<string, mixed> Model descriptor.
	 */
	public function getListedModelDescriptor( string $model_name ): array {
		// phpcs:ignore Generic.Commenting.DocComment.MissingShort
		/** @var ShowResponseData|null $listed */
		$listed = $this->listed_models[ $model_name ] ?? null;

		return null !== $listed ? $this->describeModel( $model_name, $listed ) : $this->getModelDescriptor( $model_name );
	}

	/**
	 * Builds a model descriptor from Ollama's description of the model.
	 *
	 * @since 1.3.0
	 *
	 * @param string                $model_name Model identifier.
	 * @param ShowResponseData|null $details Native model details.
	 * @return array<string, mixed> Model descriptor.
	 */
	private function describeModel( string $model_name, ?array $details ): array {
		$capabilities = $this->normalizeCapabilities( $details );
		$features     = $this->detectFeatures( $model_name, $details );
		$descriptor   = array(
			'id'                 => $model_name,
			'nativeCapabilities' => $capabilities,
			'features'           => $features,
			'contextLength'      => $this->extractContextLength( $details ),
			'thinkingLevels'     => $this->extractThinkingLevels( $details ),
		);

		if ( isset( $details['details'] ) && is_array( $details['details'] ) ) {
			foreach ( array( 'family', 'families', 'parameter_size', 'quantization_level', 'format' ) as $key ) {
				if ( isset( $details['details'][ $key ] ) ) {
					$descriptor[ $key ] = $details['details'][ $key ];
				}
			}
		}

		return $descriptor;
	}

	/**
	 * Names the cached model list after everything that decides its content.
	 *
	 * The AI Client uses one name per provider class, so with a persistent object cache
	 * a site that changed its connection or a default model kept being served the list
	 * of the previous one.
	 *
	 * @since 1.3.0
	 *
	 * @return string Cache key.
	 */
	protected function getBaseCacheKey(): string {
		$context = array(
			OllamaSettings::get_connection_type(),
			OllamaSettings::get_host(),
			OllamaSettings::get_preferred_models(),
			ZCTZ_OLLAMA_AI_CONNECTOR_VERSION,
		);

		return parent::getBaseCacheKey() . '_' . md5( (string) wp_json_encode( $context ) );
	}

	/**
	 * Keeps cached values for an hour at most.
	 *
	 * @since 1.3.0
	 *
	 * @param string                 $key      Cache key suffix.
	 * @param callable               $callback Computes the value when it is not cached.
	 * @param int|\DateInterval|null $ttl      Lifetime the AI Client asks for. Not used.
	 * @return mixed Cached or computed value.
	 */
	protected function cached( string $key, callable $callback, $ttl = null ) {
		unset( $ttl );

		return parent::cached( $key, $callback, self::MODEL_LIST_TTL );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Ollama Cloud and Ollama itself answer the same request. Both now say what each
	 * model can do in the list, so the details are only asked for when an older Ollama
	 * leaves that out.
	 *
	 * @since 1.3.0 One request lists the models of either connection.
	 * @since 1.0.0
	 *
	 * @return array<string, ModelMetadata> The discovered model metadata.
	 * @throws ResponseException When the Ollama response is missing required data.
	 */
	protected function sendListModelsRequest(): array {
		$request  = $this->createRequest( HttpMethodEnum::GET(), 'api/tags' );
		$request  = $this->getRequestAuthentication()->authenticateRequest( $request );
		$response = $this->getHttpTransporter()->send( $request );

		ResponseUtil::throwIfNotSuccessful( $response );

		$tags_data = $response->getData();
		if ( ! is_array( $tags_data ) || ! array_key_exists( 'models', $tags_data ) || ( null !== $tags_data['models'] && ! is_array( $tags_data['models'] ) ) ) {
			throw ResponseException::fromMissingData( 'Ollama', 'models' );
		}

		$this->listed_models = array();
		$models_map          = array();

		// An Ollama without any model may answer null rather than an empty list.
		foreach ( $tags_data['models'] ?? array() as $model_entry ) {
			if ( ! is_array( $model_entry ) ) {
				continue;
			}

			$model_name = isset( $model_entry['name'] ) ? $model_entry['name'] : ( $model_entry['model'] ?? '' );
			if ( ! is_string( $model_name ) || '' === $model_name ) {
				continue;
			}

			if ( ! empty( $model_entry['capabilities'] ) && is_array( $model_entry['capabilities'] ) ) {
				$this->listed_models[ $model_name ] = $model_entry;
			}

			// phpcs:ignore Generic.Commenting.DocComment.MissingShort
			/** @var ShowResponseData|null $details */
			$details  = $this->listed_models[ $model_name ] ?? $this->fetchModelDetails( $model_name );
			$metadata = $this->buildModelMetadata( $model_name, $details );
			if ( null === $metadata ) {
				continue;
			}

			$models_map[ $model_name ] = $metadata;
		}

		return $this->sortModelsMap( $models_map );
	}

	/**
	 * Sorts model metadata and places each configured default first.
	 *
	 * Listing order is how a provider expresses a preference to the AI Client:
	 * asked for a capability, the client filters this list to the models that
	 * support it and takes the first one left. Each configured default therefore
	 * goes to the front, most specific capability last, so that the text default
	 * leads a plain text request while a request that needs vision, images or
	 * embeddings still reaches the default chosen for it.
	 *
	 * @since 1.2.0 Every capability's default leads, not only the text one.
	 * @since 1.0.0
	 *
	 * @param array<string, ModelMetadata> $models_map Models keyed by model ID.
	 * @return array<string, ModelMetadata> Sorted models.
	 */
	private function sortModelsMap( array $models_map ): array {
		ksort( $models_map );

		$leading = array();

		foreach ( array( 'embedding', 'image', 'vision', 'tools', 'text' ) as $capability ) {
			$preferred = OllamaSettings::get_preferred_model( $capability );

			if ( '' === $preferred || ! isset( $models_map[ $preferred ] ) ) {
				continue;
			}

			$leading = array( $preferred => $models_map[ $preferred ] ) + $leading;
		}

		if ( array() === $leading ) {
			return $models_map;
		}

		return $leading + array_diff_key( $models_map, $leading );
	}

	/**
	 * Builds a ModelMetadata object for a single model, or returns null if the model should be skipped.
	 *
	 * Skips a model that does nothing the AI Client can ask this connector for: one that
	 * only decides, speaks or transcribes, or one whose task the connected Ollama or the
	 * installed WordPress does not support. Falls back to text-only generation when
	 * details are unavailable.
	 *
	 * @since 1.3.0 Models that do not write text are no longer offered for it.
	 * @since 1.0.0
	 *
	 * @param string                $model_name The model name.
	 * @param ShowResponseData|null $details The response data from /api/show, or null on failure.
	 * @return \WordPress\AiClient\Providers\Models\DTO\ModelMetadata|null The model metadata, or null if the model should be excluded.
	 */
	private function buildModelMetadata( string $model_name, ?array $details ): ?ModelMetadata {
		$features = $this->detectFeatures( $model_name, $details );

		if ( $features['embedding'] && defined( CapabilityEnum::class . '::EMBEDDING_GENERATION' ) ) {
			$options = array(
				new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::customOptions() ),
			);
			if ( defined( ModelConfig::class . '::KEY_DIMENSIONS' ) ) {
				$options[] = new SupportedOption( OptionEnum::dimensions() );
			}

			return new ModelMetadata(
				$model_name,
				$model_name,
				array( CapabilityEnum::embeddingGeneration() ),
				$options
			);
		}

		// Embedding-only models cannot be represented by the WordPress 7.0 API.
		if ( $features['embedding'] && ! $features['text'] ) {
			return null;
		}

		$has_vision                = $features['vision'];
		$is_image_generation_model = $features['image'];

		if ( $is_image_generation_model && ! $this->isImageGenerationAvailable() ) {
			return null;
		}

		if ( ! $is_image_generation_model && ! $features['text'] ) {
			return null;
		}

		if ( $has_vision ) {
			$input_modalities_option = new SupportedOption(
				OptionEnum::inputModalities(),
				array(
					array( ModalityEnum::text() ),
					array( ModalityEnum::text(), ModalityEnum::image() ),
				)
			);
		} else {
			$input_modalities_option = new SupportedOption(
				OptionEnum::inputModalities(),
				array( array( ModalityEnum::text() ) )
			);
		}

		if ( $is_image_generation_model ) {
			return new ModelMetadata(
				$model_name,
				$model_name,
				array(
					CapabilityEnum::imageGeneration(),
				),
				array(
					new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
					new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::image() ) ) ),
					new SupportedOption( OptionEnum::candidateCount() ),
					new SupportedOption( OptionEnum::outputMimeType(), array( 'image/png' ) ),
					new SupportedOption( OptionEnum::outputFileType(), array( FileTypeEnum::inline() ) ),
					new SupportedOption( OptionEnum::customOptions() ),
				)
			);
		}

		$options = array(
			new SupportedOption( OptionEnum::systemInstruction() ),
			new SupportedOption( OptionEnum::maxTokens() ),
			new SupportedOption( OptionEnum::temperature() ),
			new SupportedOption( OptionEnum::topP() ),
			new SupportedOption( OptionEnum::stopSequences() ),
			new SupportedOption( OptionEnum::frequencyPenalty() ),
			new SupportedOption( OptionEnum::presencePenalty() ),
			new SupportedOption( OptionEnum::customOptions() ),
			new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
			$input_modalities_option,
		);

		if ( $features['structured_output'] ) {
			$options[] = new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain', 'application/json' ) );
			$options[] = new SupportedOption( OptionEnum::outputSchema() );
		} else {
			$options[] = new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain' ) );
		}

		if ( $features['tools'] ) {
			$options[] = new SupportedOption( OptionEnum::functionDeclarations() );
		}

		return new ModelMetadata(
			$model_name,
			$model_name,
			array(
				CapabilityEnum::textGeneration(),
				CapabilityEnum::chatHistory(),
			),
			$options
		);
	}

	/**
	 * Detects normalized model features from Ollama metadata.
	 *
	 * @since 1.1.0
	 *
	 * @param string                $model_name Model identifier.
	 * @param ShowResponseData|null $details Native model details.
	 * @return array<string, bool> Feature flags.
	 */
	private function detectFeatures( string $model_name, ?array $details ): array {
		$capabilities = $this->normalizeCapabilities( $details );
		$families     = array();
		if ( isset( $details['details']['families'] ) && is_array( $details['details']['families'] ) ) {
			$families = array_values( array_filter( $details['details']['families'], 'is_string' ) );
		}

		$is_embedding = in_array( 'embedding', $capabilities, true )
			|| ( null === $details && 1 === preg_match( '/(?:^|[-_:])(embed|embedding|bge|e5)(?:[-_:]|$)|nomic-embed|all-minilm/i', $model_name ) );
		$is_image     = in_array( 'image', $capabilities, true );
		$is_text      = in_array( 'completion', $capabilities, true ) || ( empty( $capabilities ) && ! $is_embedding && ! $is_image );

		return array(
			'embedding'         => $is_embedding,
			'image'             => $is_image,
			'structured_output' => $is_text && ! OllamaSettings::is_cloud_connection() && empty( $details['remote_host'] ),
			'text'              => $is_text,
			'thinking'          => in_array( 'thinking', $capabilities, true ),
			'tools'             => in_array( 'tools', $capabilities, true ),
			'vision'            => in_array( 'vision', $capabilities, true ) || in_array( 'clip', $families, true ),
		);
	}

	/**
	 * Normalizes the capabilities returned by /api/show.
	 *
	 * @since 1.1.0
	 *
	 * @param ShowResponseData|null $details Native model details.
	 * @return list<string> Unique capability names.
	 */
	private function normalizeCapabilities( ?array $details ): array {
		if ( null === $details || ! isset( $details['capabilities'] ) || ! is_array( $details['capabilities'] ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					$details['capabilities'],
					static function ( $capability ): bool {
						return is_string( $capability ) && '' !== $capability;
					}
				)
			)
		);
	}

	/**
	 * Reports whether the connected Ollama still generates images.
	 *
	 * Asked only when an image model is installed. A version that cannot be read counts
	 * as able, because Ollama then explains the refusal itself, while hiding the model
	 * would leave an older installation without a feature that works.
	 *
	 * @since 1.3.0
	 *
	 * @return bool True when image requests can be answered.
	 */
	private function isImageGenerationAvailable(): bool {
		if ( null !== $this->image_generation_available ) {
			return $this->image_generation_available;
		}

		$version = '';

		try {
			$request  = $this->createRequest( HttpMethodEnum::GET(), 'api/version' );
			$request  = $this->getRequestAuthentication()->authenticateRequest( $request );
			$response = $this->getHttpTransporter()->send( $request );
			$data     = $response->isSuccessful() ? $response->getData() : null;
			$version  = is_array( $data ) && isset( $data['version'] ) && is_string( $data['version'] ) ? $data['version'] : '';
		} catch ( \Throwable $e ) {
			$version = '';
		}

		$this->image_generation_available = self::versionGeneratesImages( $version );

		return $this->image_generation_available;
	}

	/**
	 * Reports whether an Ollama version generates images.
	 *
	 * @since 1.3.0
	 *
	 * @param string $version Ollama version, or an empty string when unknown.
	 * @return bool True when it does, or when the version is unknown.
	 */
	public static function versionGeneratesImages( string $version ): bool {
		return '' === $version || version_compare( $version, self::IMAGE_GENERATION_REMOVED_IN, '<' );
	}

	/**
	 * Extracts the thinking controls a model advertises.
	 *
	 * Each model names its own levels, and false among them means that thinking can be
	 * switched off. Ollama reports them since 0.34.3.
	 *
	 * @since 1.3.0
	 *
	 * @param ShowResponseData|null $details Native model details.
	 * @return list<bool|string>|null Advertised controls, or null when Ollama does not say.
	 */
	private function extractThinkingLevels( ?array $details ): ?array {
		$values = $details['thinking']['values'] ?? null;

		if ( ! is_array( $values ) ) {
			return null;
		}

		$levels = array();
		foreach ( $values as $value ) {
			if ( is_bool( $value ) || ( is_string( $value ) && OllamaSettings::is_thinking_level( $value ) ) ) {
				$levels[] = $value;
			}
		}

		return array() === $levels ? null : $levels;
	}

	/**
	 * Extracts a context-window size from Ollama model_info metadata.
	 *
	 * A recent Ollama also gives it with each entry of the model list.
	 *
	 * @since 1.1.0
	 *
	 * @param ShowResponseData|null $details Native model details.
	 * @return int|null Context size when reported.
	 */
	private function extractContextLength( ?array $details ): ?int {
		if ( isset( $details['details']['context_length'] ) && is_numeric( $details['details']['context_length'] ) ) {
			return (int) $details['details']['context_length'];
		}

		if ( null === $details || ! isset( $details['model_info'] ) || ! is_array( $details['model_info'] ) ) {
			return null;
		}

		foreach ( $details['model_info'] as $key => $value ) {
			if ( is_string( $key ) && str_ends_with( $key, '.context_length' ) && is_numeric( $value ) ) {
				return (int) $value;
			}
		}

		return null;
	}

	/**
	 * Fetches model details from the Ollama /api/show endpoint.
	 *
	 * Returns null if the request fails, in which case the caller falls back
	 * to default text-generation capabilities for the model.
	 *
	 * @since 1.0.0
	 *
	 * @param string $model_name The model name.
	 * @return ShowResponseData|null The response data, or null on failure.
	 */
	private function fetchModelDetails( string $model_name ): ?array {
		if ( array_key_exists( $model_name, $this->model_details_cache ) ) {
			return $this->model_details_cache[ $model_name ];
		}

		try {
			$request  = $this->createRequest(
				HttpMethodEnum::POST(),
				'api/show',
				array( 'Content-Type' => 'application/json' ),
				array( 'name' => $model_name )
			);
			$request  = $this->getRequestAuthentication()->authenticateRequest( $request );
			$response = $this->getHttpTransporter()->send( $request );

			ResponseUtil::throwIfNotSuccessful( $response );

			// phpcs:ignore Generic.Commenting.DocComment.MissingShort
			/** @var ShowResponseData $data */
			$data                                     = $response->getData();
			$this->model_details_cache[ $model_name ] = $data;
			return $data;
		} catch ( \Throwable $e ) {
			$this->model_details_cache[ $model_name ] = null;
			return null;
		}
	}

	/**
	 * Creates a request object for the Ollama API.
	 *
	 * @since 1.0.0
	 *
	 * @param \WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum $method  The HTTP method.
	 * @param string                                                  $path    The API endpoint path, relative to the base URI.
	 * @param array<string, string|list<string>>                      $headers The request headers.
	 * @param string|array<string, mixed>|null                        $data    The request data.
	 * @return \WordPress\AiClient\Providers\Http\DTO\Request The request object.
	 */
	private function createRequest( HttpMethodEnum $method, string $path, array $headers = array(), $data = null ): Request {
		return new Request(
			$method,
			OllamaProvider::url( $path ),
			$headers,
			$data
		);
	}
}
