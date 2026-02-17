<?php
namespace PG\PostsGenerator\Providers;

use PG\PostsGenerator\Settings;
use PG\PostsGenerator\HttpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OpenAI {

	public static function has_key() {
		return ! empty( Settings::get( 'openai_api_key' ) );
	}

	public static function completion( $messages, $model_key = 'premium', $max_tokens = 2000, $timeout = 90, $context = [] ) {
		$key = Settings::get( 'openai_api_key' );
		$model = $model_key === 'economy' ? Settings::get( 'openai_model_economy', 'gpt-4o-mini' ) : Settings::get( 'openai_model_premium', 'gpt-4.1' );
		if ( empty( $key ) ) {
			$mock = self::mock_completion( $messages, $model_key );
			$mock['model'] = $model;
			return $mock;
		}
		$timeout_sec = (int) $timeout;
		if ( $timeout_sec < 60 ) {
			$timeout_sec = (int) Settings::get( 'openai_timeout', 120 );
		}
		$body = [
			'model'                  => $model,
			'messages'               => $messages,
			'max_completion_tokens'   => (int) $max_tokens,
		];
		$url = 'https://api.openai.com/v1/chat/completions';
		$context = array_merge( $context, [ 'model' => $model ] );
		$res = HttpHelper::post( $url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $key,
				'Content-Type' => 'application/json',
			],
			'body'    => wp_json_encode( $body ),
			'timeout' => $timeout_sec,
		], $context );
		if ( is_wp_error( $res ) ) {
			return [ 'error' => $res->get_error_message(), 'usage' => [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ], 'model' => $model ];
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code !== 200 || empty( $data['choices'][0]['message']['content'] ) ) {
			return [ 'error' => $data['error']['message'] ?? 'Unknown API error', 'usage' => $data['usage'] ?? [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ], 'model' => $model ];
		}
		return [
			'content' => $data['choices'][0]['message']['content'],
			'usage'   => $data['usage'] ?? [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ],
			'model'   => $model,
		];
	}

	/**
	 * Call OpenAI Responses API with optional tools.
	 *
	 * @param mixed $input Input string or message array for Responses API.
	 * @param string $model_key Model key: research|premium|economy|nano or direct model name.
	 * @param int $max_output_tokens Max output tokens.
	 * @param array $tools Tools array for Responses API.
	 * @param int $timeout HTTP timeout seconds.
	 * @return array {content, usage, citations, error?}
	 */
	public static function responses( $input, $model_key = 'research', $max_output_tokens = 800, $tools = [], $timeout = 90, $response_format = null, $context = [] ) {
		$key = Settings::get( 'openai_api_key' );
		if ( empty( $key ) ) {
			return [ 'error' => 'Missing OpenAI API key', 'content' => '', 'usage' => [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ], 'citations' => [], 'model' => (string) $model_key ];
		}

		$model = $model_key;
		if ( $model_key === 'research' ) {
			$model = Settings::get( 'openai_model_research', Settings::get( 'openai_model_premium', 'gpt-4.1' ) );
		} elseif ( $model_key === 'premium' ) {
			$model = Settings::get( 'openai_model_premium', 'gpt-4.1' );
		} elseif ( $model_key === 'economy' ) {
			$model = Settings::get( 'openai_model_economy', 'gpt-4o-mini' );
		} elseif ( $model_key === 'nano' ) {
			$model = Settings::get( 'openai_model_nano', 'gpt-4o-mini' );
		}

		$body = [
			'model'             => $model,
			'input'             => $input,
			'tools'             => $tools,
			'tool_choice'       => 'auto',
			'max_output_tokens' => (int) $max_output_tokens,
		];
		if ( $response_format ) {
			$body['response_format'] = $response_format;
		}
		$timeout_sec = (int) $timeout;
		if ( $timeout_sec < 60 ) {
			$timeout_sec = (int) Settings::get( 'openai_timeout', 120 );
		}
		$url = 'https://api.openai.com/v1/responses';
		$context = array_merge( $context, [ 'model' => $model ] );
		$res = HttpHelper::post( $url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( $body ),
			'timeout' => $timeout_sec,
		], $context );
		if ( is_wp_error( $res ) ) {
			return [ 'error' => $res->get_error_message(), 'content' => '', 'usage' => [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ], 'citations' => [], 'model' => $model ];
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code !== 200 || empty( $data ) ) {
			return [ 'error' => $data['error']['message'] ?? 'Unknown API error', 'content' => '', 'usage' => $data['usage'] ?? [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ], 'citations' => [], 'model' => $model ];
		}

		$content = '';
		if ( ! empty( $data['output_text'] ) && is_string( $data['output_text'] ) ) {
			$content = $data['output_text'];
		} elseif ( ! empty( $data['output'] ) && is_array( $data['output'] ) ) {
			$pieces = [];
			foreach ( $data['output'] as $out ) {
				if ( empty( $out['content'] ) || ! is_array( $out['content'] ) ) {
					continue;
				}
				foreach ( $out['content'] as $c ) {
					if ( isset( $c['text'] ) && is_string( $c['text'] ) ) {
						$pieces[] = $c['text'];
					} elseif ( isset( $c['output_text'] ) && is_string( $c['output_text'] ) ) {
						$pieces[] = $c['output_text'];
					}
				}
			}
			$content = trim( implode( "\n", $pieces ) );
		}

		$citations = [];
		if ( ! empty( $data['output'] ) && is_array( $data['output'] ) ) {
			foreach ( $data['output'] as $out ) {
				if ( empty( $out['content'] ) || ! is_array( $out['content'] ) ) {
					continue;
				}
				foreach ( $out['content'] as $c ) {
					if ( empty( $c['annotations'] ) || ! is_array( $c['annotations'] ) ) {
						continue;
					}
					foreach ( $c['annotations'] as $ann ) {
						if ( empty( $ann['url'] ) || ! is_string( $ann['url'] ) ) {
							continue;
						}
						$url = trim( $ann['url'] );
						$title = isset( $ann['title'] ) && is_string( $ann['title'] ) ? trim( $ann['title'] ) : '';
						$citations[ $url ] = [ 'title' => $title, 'url' => $url ];
					}
				}
			}
		}

		return [
			'content'   => $content,
			'usage'     => $data['usage'] ?? [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ],
			'citations' => array_values( $citations ),
			'model'     => $model,
		];
	}

	/**
	 * Generate embeddings for an array of texts.
	 *
	 * @param array $texts
	 * @param string $model
	 * @param int $timeout
	 * @return array {vectors, usage, error?}
	 */
	public static function embeddings( $texts, $model = 'text-embedding-3-small', $timeout = 90 ) {
		$key = Settings::get( 'openai_api_key' );
		if ( empty( $key ) ) {
			return [ 'error' => 'Missing OpenAI API key', 'vectors' => [], 'usage' => [ 'prompt_tokens' => 0 ] ];
		}
		if ( ! is_array( $texts ) ) {
			$texts = [ (string) $texts ];
		}
		$body = [
			'model' => $model,
			'input' => array_values( $texts ),
		];
		$url = 'https://api.openai.com/v1/embeddings';
		$res = HttpHelper::post( $url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( $body ),
			'timeout' => (int) $timeout,
		], [ 'model' => $model ] );
		if ( is_wp_error( $res ) ) {
			return [ 'error' => $res->get_error_message(), 'vectors' => [], 'usage' => [ 'prompt_tokens' => 0 ] ];
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code !== 200 || empty( $data['data'] ) ) {
			return [ 'error' => $data['error']['message'] ?? 'Unknown API error', 'vectors' => [], 'usage' => $data['usage'] ?? [ 'prompt_tokens' => 0 ] ];
		}
		$vectors = [];
		foreach ( $data['data'] as $item ) {
			if ( isset( $item['embedding'] ) && is_array( $item['embedding'] ) ) {
				$vectors[] = $item['embedding'];
			}
		}
		return [
			'vectors' => $vectors,
			'usage'   => $data['usage'] ?? [ 'prompt_tokens' => 0 ],
		];
	}

	/** Generează un query scurt în engleză pentru căutare imagine (Pexels). */
	public static function get_image_search_query( $title, $category = '', $angle = '' ) {
		$prompt = sprintf(
			'Blog post title: "%s". Category: %s. Theme/angle: %s. Reply with ONLY a short English phrase (3-6 words) to search for a relevant stock photo. No quotes, no explanation. Examples: "bathroom cleaning product", "homemade cookies kitchen", "gardening plants watering".',
			$title,
			$category ?: 'general',
			$angle ?: 'informative'
		);
		$out = self::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 50, 15 );
		if ( ! empty( $out['error'] ) ) {
			return null;
		}
		$phrase = trim( preg_replace( '/^["\']|["\']$/','', $out['content'] ) );
		return $phrase ?: null;
	}

	public static function mock_completion( $messages, $model_key = 'premium' ) {
		$last = end( $messages );
		$input = is_array( $last ) && isset( $last['content'] ) ? $last['content'] : '';
		$seed = crc32( $input . $model_key ) % 10000;
		$word_min = (int) Settings::get( 'word_range_min', 900 );
		$word_max = (int) Settings::get( 'word_range_max', 1400 );
		$words = $seed % ( $word_max - $word_min + 1 ) + $word_min;
		$strict = (bool) Settings::get( 'strict_facebook_mode', true );
		if ( $strict && ( strpos( $input, 'Write a full blog post' ) !== false || strpos( $input, 'Rewrite this Romanian' ) !== false ) ) {
			$p = "Lorem ipsum dolor sit amet. Sed do eiusmod tempor incididunt. ";
			$intro = trim( implode( ' ', array_slice( explode( ' ', str_repeat( $p, 25 ) ), 0, 80 ) ) );
			$content = '<h1>Mock titlu articol</h1><p>Subtitlu scurt.</p><p><strong>TL;DR</strong> Rezumat în trei rânduri. Conținut util. Sfaturi practice.</p>';
			$content .= '<p>' . $intro . '</p><h2>Secțiune 1</h2><p>Conținut. Dacă ai probleme, fă pașii aceștia. În 2 minute poți verifica.</p>';
			$content .= '<h2>Greșeli frecvente</h2><ul><li>Greșeală 1</li><li>Greșeală 2</li></ul>';
			$content .= '<h2>Dacă nu merge, încearcă…</h2><ul><li>Alternativa 1</li><li>Alternativa 2</li></ul>';
			$content .= '<h2>Mini-checklist</h2><ul><li>Pas 1</li><li>Pas 2</li><li>Pas 3</li><li>Pas 4</li><li>Pas 5</li><li>Pas 6</li><li>Pas 7</li><li>Pas 8</li></ul>';
			$content .= '<p>Vezi și: alte articole utile.</p>';
			return [
				'content' => $content,
				'usage'   => [ 'prompt_tokens' => 100, 'completion_tokens' => $words ],
			];
		}
		$paragraph = "Lorem ipsum dolor sit amet, consectetur adipiscing elit. Sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. ";
		$repeat = (int) ceil( $words / 15 );
		$content = trim( str_repeat( $paragraph, $repeat ) );
		$content = implode( "\n\n", array_slice( explode( ' ', $content ), 0, $words ) );
		return [
			'content' => $content,
			'usage'   => [ 'prompt_tokens' => 100, 'completion_tokens' => $words ],
			'model'   => $model_key === 'economy' ? Settings::get( 'openai_model_economy', 'gpt-4o-mini' ) : Settings::get( 'openai_model_premium', 'gpt-4.1' ),
		];
	}
}
