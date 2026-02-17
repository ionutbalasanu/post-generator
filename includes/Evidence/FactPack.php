<?php
namespace PG\PostsGenerator\Evidence;

use PG\PostsGenerator\Providers\OpenAI;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FactPack {

	/**
	 * Build a strict factual pack from source text.
	 *
	 * @param array $source_pack
	 * @param bool  $use_llm
	 * @return array{
	 *   ok:bool,
	 *   fact_pack:array<string,mixed>,
	 *   issues:array<int,string>,
	 *   usage:array<string,int>,
	 *   model:string
	 * }
	 */
	public static function build( array $source_pack, $use_llm = true ) {
		$sources = is_array( $source_pack['sources'] ?? null ) ? $source_pack['sources'] : [];
		$sources = array_values(
			array_filter(
				$sources,
				function( $s ) {
					return is_array( $s ) && ! empty( $s['full_text'] ?? $s['text'] ?? '' );
				}
			)
		);
		if ( empty( $sources ) ) {
			return [
				'ok'        => false,
				'fact_pack' => [],
				'issues'    => [ 'no_sources' ],
				'usage'     => [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ],
				'model'     => '',
			];
		}

		$usage = [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ];
		$model_used = '';
		$fact_pack = [];

		if ( $use_llm && OpenAI::has_key() ) {
			$prompt = self::build_prompt( $sources );
			$model_key = (string) Settings::get( 'pg_news_model_polish', 'economy' );
			if ( ! in_array( $model_key, [ 'economy', 'premium' ], true ) ) {
				$model_key = 'economy';
			}
			$out = OpenAI::completion(
				[ [ 'role' => 'user', 'content' => $prompt ] ],
				$model_key,
				1200,
				90,
				[ 'step' => 'fact_pack' ]
			);
			if ( empty( $out['error'] ) ) {
				$usage = [
					'prompt_tokens'     => (int) ( $out['usage']['prompt_tokens'] ?? 0 ),
					'completion_tokens' => (int) ( $out['usage']['completion_tokens'] ?? 0 ),
				];
				$model_used = (string) ( $out['model'] ?? '' );
				$fact_pack = self::parse_json( (string) ( $out['content'] ?? '' ) );
			}
		}

		if ( empty( $fact_pack ) ) {
			$fact_pack = self::fallback_fact_pack( $sources );
		}

		$fact_pack = self::normalize_fact_pack( $fact_pack, count( $sources ) );
		$issues = [];

		$number_validation = self::validate_numbers_anchored( $fact_pack, $sources );
		if ( ! empty( $number_validation['issues'] ) ) {
			$issues = array_merge( $issues, $number_validation['issues'] );
		}
		if ( empty( $fact_pack['key_facts'] ) ) {
			$issues[] = 'empty_key_facts';
		}

		return [
			'ok'        => empty( $issues ),
			'fact_pack' => $fact_pack,
			'issues'    => array_values( array_unique( $issues ) ),
			'usage'     => $usage,
			'model'     => $model_used,
		];
	}

	/**
	 * Validate numeric claims are anchored to source text.
	 *
	 * @param array $fact_pack
	 * @param array $sources
	 * @return array{ok:bool,issues:array<int,string>}
	 */
	public static function validate_numbers_anchored( array $fact_pack, array $sources ) {
		$issues = [];
		$numbers = is_array( $fact_pack['numbers'] ?? null ) ? $fact_pack['numbers'] : [];
		if ( empty( $numbers ) ) {
			return [ 'ok' => true, 'issues' => [] ];
		}

		$corpus = '';
		foreach ( $sources as $source ) {
			$corpus .= ' ' . Text::normalize_utf8( (string) ( $source['full_text'] ?? ( $source['text'] ?? '' ) ) );
		}
		$corpus_lower = mb_strtolower( $corpus, 'UTF-8' );

		foreach ( $numbers as $item ) {
			$value = is_array( $item ) ? Text::normalize_utf8( (string) ( $item['value'] ?? '' ) ) : Text::normalize_utf8( (string) $item );
			if ( $value === '' ) {
				continue;
			}
			if ( mb_strpos( $corpus_lower, mb_strtolower( $value, 'UTF-8' ) ) === false ) {
				$issues[] = 'NUMBER_NOT_ANCHORED:' . $value;
			}
		}
		return [ 'ok' => empty( $issues ), 'issues' => $issues ];
	}

	private static function build_prompt( array $sources ) {
		$chunks = [];
		foreach ( $sources as $idx => $source ) {
			$url = Text::normalize_utf8( (string) ( $source['url'] ?? '' ) );
			$title = Text::normalize_utf8( (string) ( $source['title'] ?? '' ) );
			$outlet = Text::normalize_utf8( (string) ( $source['outlet'] ?? ( $source['publisher'] ?? '' ) ) );
			$published_at = Text::normalize_utf8( (string) ( $source['published_at'] ?? '' ) );
			$excerpt = Text::normalize_utf8( (string) ( $source['excerpt'] ?? '' ) );
			$text = Text::normalize_utf8( (string) ( $source['full_text'] ?? ( $source['text'] ?? '' ) ) );
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, 2600, 'UTF-8' );
			} else {
				$text = substr( $text, 0, 2600 );
			}
			$chunks[] = "SOURCE[{$idx}] outlet={$outlet}\ntitle={$title}\nurl={$url}\npublished_at={$published_at}\nexcerpt={$excerpt}\nfull_text={$text}";
		}

		$prompt = "Extrage exclusiv fapte sustinute explicit de sursele de mai jos. Fara inventii, fara extrapolare.\n";
		$prompt .= "Raspunsul trebuie sa fie DOAR JSON valid (fara markdown) cu EXACT aceste chei:\n";
		$prompt .= "event_summary (string, 2-3 propozitii),\n";
		$prompt .= "key_facts (array de obiecte {fact, source_index, certainty}),\n";
		$prompt .= "quotes (array de obiecte {quote, speaker, source_index}),\n";
		$prompt .= "numbers (array de obiecte {value, what_it_refers_to, source_index}),\n";
		$prompt .= "open_questions (array string),\n";
		$prompt .= "timeline (array de obiecte {date, event, source_index}).\n";
		$prompt .= "Reguli stricte:\n";
		$prompt .= "- certainty doar: high, medium, low.\n";
		$prompt .= "- max 2 quote-uri, fiecare <=20 cuvinte.\n";
		$prompt .= "- orice sursa foloseste index valid.\n";
		$prompt .= "- daca o informatie nu e in surse, trece in open_questions.\n\n";
		$prompt .= implode( "\n\n", $chunks );
		return $prompt;
	}

	private static function parse_json( $text ) {
		$text = trim( (string) $text );
		if ( $text === '' ) {
			return [];
		}
		$data = json_decode( $text, true );
		if ( is_array( $data ) ) {
			return $data;
		}
		if ( preg_match( '/\{[\s\S]*\}/', $text, $m ) ) {
			$data = json_decode( $m[0], true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}
		return [];
	}

	private static function fallback_fact_pack( array $sources ) {
		$key_facts = [];
		$timeline = [];
		foreach ( $sources as $idx => $source ) {
			$text = Text::normalize_utf8( (string) ( $source['full_text'] ?? ( $source['text'] ?? '' ) ) );
			if ( $text === '' ) {
				continue;
			}
			$sentences = preg_split( '/(?<=[\.\!\?])\s+/u', $text );
			if ( is_array( $sentences ) ) {
				foreach ( $sentences as $sentence ) {
					$sentence = trim( (string) $sentence );
					if ( mb_strlen( $sentence, 'UTF-8' ) < 45 ) {
						continue;
					}
					$key_facts[] = [
						'fact'        => $sentence,
						'source_index'=> $idx,
						'certainty'   => 'medium',
					];
					break;
				}
			}
			$date = Text::normalize_utf8( (string) ( $source['published_at'] ?? '' ) );
			if ( $date !== '' ) {
				$timeline[] = [
					'date'        => $date,
					'event'       => 'Publicare actualizare in sursa.',
					'source_index'=> $idx,
				];
			}
		}

		return [
			'event_summary'  => 'Sursele indica evolutii recente asupra subiectului, dar unele detalii raman in curs de clarificare.',
			'key_facts'      => $key_facts,
			'quotes'         => [],
			'numbers'        => [],
			'open_questions' => [ 'Unele detalii operative sau cronologice nu sunt confirmate unitar in toate sursele.' ],
			'timeline'       => $timeline,
		];
	}

	private static function normalize_fact_pack( array $fact_pack, $source_count ) {
		$normalized = [
			'event_summary'  => Text::normalize_utf8( (string) ( $fact_pack['event_summary'] ?? '' ) ),
			'key_facts'      => [],
			'quotes'         => [],
			'numbers'        => [],
			'open_questions' => [],
			'timeline'       => [],
			// Backward compatibility for existing pipeline code.
			'bullet_facts'        => [],
			'who_said_what'       => [],
			'unknowns'            => [],
			'safe_phrasing_rules' => [ 'Cand informatia nu este confirmata, marcheaza explicit incertitudinea.' ],
		];

		$key_facts = is_array( $fact_pack['key_facts'] ?? null ) ? $fact_pack['key_facts'] : [];
		foreach ( $key_facts as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$fact = Text::normalize_utf8( (string) ( $item['fact'] ?? '' ) );
			if ( $fact === '' ) {
				continue;
			}
			$source_index = (int) ( $item['source_index'] ?? 0 );
			$source_index = max( 0, min( max( 0, $source_count - 1 ), $source_index ) );
			$certainty = strtolower( trim( (string) ( $item['certainty'] ?? 'medium' ) ) );
			if ( ! in_array( $certainty, [ 'high', 'medium', 'low' ], true ) ) {
				$certainty = 'medium';
			}
			$row = [
				'fact'         => $fact,
				'source_index' => $source_index,
				'certainty'    => $certainty,
			];
			$normalized['key_facts'][] = $row;
			$normalized['bullet_facts'][] = [
				'fact'         => $fact,
				'source_index' => $source_index,
			];
		}

		$quotes = is_array( $fact_pack['quotes'] ?? null ) ? $fact_pack['quotes'] : [];
		$quotes = array_slice( $quotes, 0, 2 );
		foreach ( $quotes as $quote_item ) {
			if ( ! is_array( $quote_item ) ) {
				continue;
			}
			$quote = Text::normalize_utf8( (string) ( $quote_item['quote'] ?? '' ) );
			if ( $quote === '' ) {
				continue;
			}
			if ( preg_match_all( '/[\p{L}\p{N}]+/u', $quote, $m ) && count( $m[0] ) > 20 ) {
				$quote = implode( ' ', array_slice( $m[0], 0, 20 ) );
			}
			$speaker = Text::normalize_utf8( (string) ( $quote_item['speaker'] ?? '' ) );
			$source_index = (int) ( $quote_item['source_index'] ?? 0 );
			$source_index = max( 0, min( max( 0, $source_count - 1 ), $source_index ) );
			$normalized['quotes'][] = [
				'quote'        => $quote,
				'speaker'      => $speaker,
				'source_index' => $source_index,
			];
			$normalized['who_said_what'][] = [
				'speaker'      => $speaker,
				'claim'        => $quote,
				'source_index' => $source_index,
			];
		}

		$numbers = is_array( $fact_pack['numbers'] ?? null ) ? $fact_pack['numbers'] : [];
		foreach ( $numbers as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			$value = Text::normalize_utf8( (string) ( $n['value'] ?? '' ) );
			if ( $value === '' ) {
				continue;
			}
			$ref = Text::normalize_utf8( (string) ( $n['what_it_refers_to'] ?? '' ) );
			$source_index = (int) ( $n['source_index'] ?? 0 );
			$source_index = max( 0, min( max( 0, $source_count - 1 ), $source_index ) );
			$normalized['numbers'][] = [
				'value'             => $value,
				'what_it_refers_to' => $ref,
				'source_index'      => $source_index,
			];
		}

		$questions = is_array( $fact_pack['open_questions'] ?? null ) ? $fact_pack['open_questions'] : [];
		foreach ( $questions as $q ) {
			$q = Text::normalize_utf8( (string) $q );
			if ( $q === '' ) {
				continue;
			}
			$normalized['open_questions'][] = $q;
			$normalized['unknowns'][] = $q;
		}

		$timeline = is_array( $fact_pack['timeline'] ?? null ) ? $fact_pack['timeline'] : [];
		foreach ( $timeline as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$date = Text::normalize_utf8( (string) ( $entry['date'] ?? '' ) );
			$event = Text::normalize_utf8( (string) ( $entry['event'] ?? '' ) );
			if ( $date === '' && $event === '' ) {
				continue;
			}
			$source_index = (int) ( $entry['source_index'] ?? 0 );
			$source_index = max( 0, min( max( 0, $source_count - 1 ), $source_index ) );
			$normalized['timeline'][] = [
				'date'        => $date,
				'event'       => $event,
				'source_index'=> $source_index,
			];
		}

		if ( empty( $normalized['event_summary'] ) ) {
			$normalized['event_summary'] = 'Sursele consultate confirma evolutii recente, dar unele elemente raman inca in clarificare.';
		}
		if ( empty( $normalized['open_questions'] ) ) {
			$normalized['open_questions'] = [ 'Unele puncte raman neclare in sursele disponibile la acest moment.' ];
			$normalized['unknowns'] = $normalized['open_questions'];
		}

		return $normalized;
	}
}

