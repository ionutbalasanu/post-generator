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
	 * Build a compact fact pack from source pack.
	 *
	 * @param array $source_pack
	 * @param bool  $use_llm
	 * @return array{
	 *   ok:bool,
	 *   fact_pack:array<string,mixed>,
	 *   issues:array<int,string>,
	 *   usage:array<string,int>
	 * }
	 */
	public static function build( array $source_pack, $use_llm = true ) {
		$sources = is_array( $source_pack['sources'] ?? null ) ? $source_pack['sources'] : [];
		$sources = array_values( array_filter( $sources, function( $s ) {
			return is_array( $s ) && ! empty( $s['text'] );
		} ) );
		if ( empty( $sources ) ) {
			return [
				'ok'       => false,
				'fact_pack'=> [],
				'issues'   => [ 'no_sources' ],
				'usage'    => [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ],
			];
		}

		$usage = [ 'prompt_tokens' => 0, 'completion_tokens' => 0 ];
		$fact_pack = [];

		if ( $use_llm && OpenAI::has_key() ) {
			$prompt = self::build_prompt( $sources );
			$model_key = (string) Settings::get( 'pg_news_model_write', 'economy' );
			if ( ! in_array( $model_key, [ 'economy', 'premium' ], true ) ) {
				$model_key = 'economy';
			}
			$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 1200, 90, [ 'step' => 'fact_pack' ] );
			if ( empty( $out['error'] ) ) {
				$usage = [
					'prompt_tokens'     => (int) ( $out['usage']['prompt_tokens'] ?? 0 ),
					'completion_tokens' => (int) ( $out['usage']['completion_tokens'] ?? 0 ),
				];
				$fact_pack = self::parse_json( (string) ( $out['content'] ?? '' ) );
			}
		}

		if ( empty( $fact_pack ) ) {
			$fact_pack = self::fallback_fact_pack( $sources );
		}

		$fact_pack = self::normalize_fact_pack( $fact_pack );
		$number_validation = self::validate_numbers_anchored( $fact_pack, $sources );
		$ok = empty( $number_validation['issues'] );

		return [
			'ok'        => $ok,
			'fact_pack' => $fact_pack,
			'issues'    => $number_validation['issues'],
			'usage'     => $usage,
		];
	}

	/**
	 * Validate that numeric claims in fact_pack are present in source text.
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
			$corpus .= ' ' . Text::normalize_utf8( (string) ( $source['text'] ?? '' ) );
		}
		$corpus_lower = mb_strtolower( $corpus, 'UTF-8' );
		foreach ( $numbers as $item ) {
			if ( is_array( $item ) ) {
				$value = Text::normalize_utf8( (string) ( $item['value'] ?? '' ) );
			} else {
				$value = Text::normalize_utf8( (string) $item );
			}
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
			$text = Text::normalize_utf8( (string) ( $source['text'] ?? '' ) );
			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, 1800, 'UTF-8' );
			} else {
				$text = substr( $text, 0, 1800 );
			}
			$chunks[] = "SOURCE[{$idx}] title={$title}\nurl={$url}\ntext={$text}";
		}

		$prompt = "Extrage fapte jurnalistice strict din sursele de mai jos. Fara inventii.\n";
		$prompt .= "Returneaza DOAR JSON valid cu cheile exacte:\n";
		$prompt .= "bullet_facts (array de obiecte {fact, source_index}), timeline (array de obiecte {event, when, source_index}), who_said_what (array de obiecte {speaker, claim, source_index}), numbers (array de obiecte {value, context, source_index}), unknowns (array string), safe_phrasing_rules (array string).\n";
		$prompt .= "Reguli:\n";
		$prompt .= "- orice cifra in numbers trebuie sa existe textual in sursa.\n";
		$prompt .= "- daca nu exista date, lasa campurile goale.\n";
		$prompt .= "- nu adauga citate directe lungi.\n\n";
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
		$facts = [];
		$unknowns = [
			'Nu este clar din sursele consultate care sunt toate implicatiile pe termen mediu.',
		];
		foreach ( $sources as $idx => $source ) {
			$text = Text::normalize_utf8( (string) ( $source['text'] ?? '' ) );
			if ( $text === '' ) {
				continue;
			}
			$sentences = preg_split( '/(?<=[\.\!\?])\s+/u', $text );
			$first = '';
			if ( is_array( $sentences ) ) {
				foreach ( $sentences as $sentence ) {
					$sentence = trim( (string) $sentence );
					if ( mb_strlen( $sentence, 'UTF-8' ) < 40 ) {
						continue;
					}
					$first = $sentence;
					break;
				}
			}
			if ( $first !== '' ) {
				$facts[] = [
					'fact'         => $first,
					'source_index' => $idx,
				];
			}
		}
		return [
			'bullet_facts'         => $facts,
			'timeline'             => [],
			'who_said_what'        => [],
			'numbers'              => [],
			'unknowns'             => $unknowns,
			'safe_phrasing_rules'  => [
				'Foloseste formulari prudente cand datele lipsesc.',
				'Evita concluzii absolute fara ancorare in surse.',
			],
		];
	}

	private static function normalize_fact_pack( array $fact_pack ) {
		$normalized = [
			'bullet_facts'        => [],
			'timeline'            => [],
			'who_said_what'       => [],
			'numbers'             => [],
			'unknowns'            => [],
			'safe_phrasing_rules' => [],
		];
		foreach ( array_keys( $normalized ) as $key ) {
			$val = $fact_pack[ $key ] ?? [];
			$normalized[ $key ] = is_array( $val ) ? $val : [];
		}
		return $normalized;
	}
}
