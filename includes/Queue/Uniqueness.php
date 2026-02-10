<?php
namespace PG\PostsGenerator\Queue;

use PG\PostsGenerator\DB;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Providers\OpenAI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Uniqueness {

	private static function get_stopwords() {
		return [
			'și','si','sau','dar','că','ca','de','din','la','în','in','pe','cu','fără','fara','un','o','unei','unei',
			'este','sunt','fost','fi','pentru','care','ce','cine','când','cand','unde','cum','mai','doar','nu','da',
			'aceasta','acesta','acești','aceasta','aceste','acel','acea','acele','acolo','aici','îți','iti','ți','ti',
			'îți','ți','vă','va','voi','tu','noi','ei','ele','lui','lor','meu','ta','tău','tau',
		];
	}

	public static function normalize_text( $html ) {
		$text = is_string( $html ) ? $html : '';
		$text = strip_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$text = mb_strtolower( $text );
		$text = self::strip_diacritics( $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text );
		$text = preg_replace( '/\s+/', ' ', $text );
		return trim( $text );
	}

	public static function normalize_text_strict( $text ) {
		$text = is_string( $text ) ? $text : '';
		$text = wp_check_invalid_utf8( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = mb_strtolower( $text );
		$text = self::strip_diacritics( $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text );
		$text = preg_replace( '/\s+/', ' ', $text );
		return trim( $text );
	}

	private static function strip_diacritics( $text ) {
		return strtr( (string) $text, [
			'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
			'Ă' => 'a', 'Â' => 'a', 'Î' => 'i', 'Ș' => 's', 'Ş' => 's', 'Ț' => 't', 'Ţ' => 't',
		] );
	}

	private static function tokenize( $text ) {
		$words = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$stop = array_flip( self::get_stopwords() );
		$tokens = [];
		foreach ( $words as $w ) {
			if ( mb_strlen( $w ) < 3 ) {
				continue;
			}
			if ( isset( $stop[ $w ] ) ) {
				continue;
			}
			$tokens[] = $w;
		}
		return $tokens;
	}

	public static function title_tokens( $title ) {
		$text = self::normalize_text_strict( (string) $title );
		$parts = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( empty( $parts ) ) {
			return [];
		}
		$out = [];
		foreach ( $parts as $part ) {
			if ( mb_strlen( $part ) < 3 ) {
				continue;
			}
			$out[] = $part;
		}
		return array_values( array_unique( $out ) );
	}

	public static function title_jaccard( $title_a, $title_b ) {
		$a = self::title_tokens( $title_a );
		$b = self::title_tokens( $title_b );
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$set_a = array_fill_keys( $a, true );
		$set_b = array_fill_keys( $b, true );
		$intersection = count( array_intersect_key( $set_a, $set_b ) );
		$union = count( $set_a + $set_b );
		if ( $union <= 0 ) {
			return 0.0;
		}
		return (float) $intersection / (float) $union;
	}

	public static function title_ngrams( $title, $n = 3 ) {
		$text = preg_replace( '/\s+/', ' ', self::normalize_text_strict( $title ) );
		$text = str_replace( ' ', '_', $text );
		$n = max( 2, (int) $n );
		if ( mb_strlen( $text ) < $n ) {
			return [];
		}
		$out = [];
		$len = mb_strlen( $text );
		for ( $i = 0; $i <= $len - $n; $i++ ) {
			$out[] = mb_substr( $text, $i, $n );
		}
		return array_values( array_unique( $out ) );
	}

	public static function title_jaccard_ngrams( $title_a, $title_b, $n = 3 ) {
		$a = self::title_ngrams( $title_a, $n );
		$b = self::title_ngrams( $title_b, $n );
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$set_a = array_fill_keys( $a, true );
		$set_b = array_fill_keys( $b, true );
		$intersection = count( array_intersect_key( $set_a, $set_b ) );
		$union = count( $set_a + $set_b );
		return $union > 0 ? (float) $intersection / (float) $union : 0.0;
	}

	public static function simhash_bits( $text ) {
		$tokens = self::tokenize( $text );
		if ( empty( $tokens ) ) {
			return str_repeat( '0', 64 );
		}
		$vec = array_fill( 0, 64, 0 );
		foreach ( $tokens as $t ) {
			$hex = substr( md5( $t ), 0, 16 );
			$bin = base_convert( $hex, 16, 2 );
			$bin = str_pad( $bin, 64, '0', STR_PAD_LEFT );
			for ( $i = 0; $i < 64; $i++ ) {
				$vec[ $i ] += ( $bin[ $i ] === '1' ) ? 1 : -1;
			}
		}
		$bits = '';
		for ( $i = 0; $i < 64; $i++ ) {
			$bits .= ( $vec[ $i ] >= 0 ) ? '1' : '0';
		}
		return $bits;
	}

	public static function bits_to_decimal( $bits ) {
		$bits = preg_replace( '/[^01]/', '', (string) $bits );
		if ( $bits === '' ) {
			return '0';
		}
		$bits = str_pad( $bits, 64, '0', STR_PAD_LEFT );
		return self::bits_to_uint64_string( $bits );
	}

	public static function decimal_to_bits( $dec ) {
		$dec = (string) $dec;
		if ( $dec === '' || $dec === '0' ) {
			return str_repeat( '0', 64 );
		}
		$num = preg_replace( '/[^0-9]/', '', $dec );
		if ( $num === '' ) {
			return str_repeat( '0', 64 );
		}
		$bits = '';
		while ( $num !== '0' ) {
			$carry = 0;
			$next = '';
			$len = strlen( $num );
			for ( $i = 0; $i < $len; $i++ ) {
				$digit = (int) $num[ $i ];
				$value = $carry * 10 + $digit;
				$q = intdiv( $value, 2 );
				$r = $value % 2;
				if ( $next !== '' || $q !== 0 ) {
					$next .= (string) $q;
				}
				$carry = $r;
			}
			$bits = (string) $carry . $bits;
			$num = $next === '' ? '0' : $next;
		}
		return str_pad( substr( $bits, -64 ), 64, '0', STR_PAD_LEFT );
	}

	public static function bits_to_uint64_string( $bits ) {
		$bits = str_pad( preg_replace( '/[^01]/', '', (string) $bits ), 64, '0', STR_PAD_LEFT );
		$dec = '0';
		for ( $i = 0; $i < 64; $i++ ) {
			$dec = self::mul_decimal_string( $dec, 2 );
			if ( $bits[ $i ] === '1' ) {
				$dec = self::add_decimal_string( $dec, 1 );
			}
		}
		return $dec;
	}

	private static function add_decimal_string( $num, $int ) {
		$carry = (int) $int;
		$out = '';
		$num = strrev( (string) $num );
		$len = strlen( $num );
		for ( $i = 0; $i < $len; $i++ ) {
			$sum = (int) $num[ $i ] + $carry;
			$out .= (string) ( $sum % 10 );
			$carry = intdiv( $sum, 10 );
		}
		while ( $carry > 0 ) {
			$out .= (string) ( $carry % 10 );
			$carry = intdiv( $carry, 10 );
		}
		return strrev( $out );
	}

	private static function mul_decimal_string( $num, $factor ) {
		$num = strrev( (string) $num );
		$factor = (int) $factor;
		$carry = 0;
		$out = '';
		$len = strlen( $num );
		for ( $i = 0; $i < $len; $i++ ) {
			$p = (int) $num[ $i ] * $factor + $carry;
			$out .= (string) ( $p % 10 );
			$carry = intdiv( $p, 10 );
		}
		while ( $carry > 0 ) {
			$out .= (string) ( $carry % 10 );
			$carry = intdiv( $carry, 10 );
		}
		$out = strrev( $out );
		return ltrim( $out, '0' ) === '' ? '0' : ltrim( $out, '0' );
	}

	public static function hamming_distance( $bits_a, $bits_b ) {
		$a = str_pad( $bits_a, 64, '0', STR_PAD_LEFT );
		$b = str_pad( $bits_b, 64, '0', STR_PAD_LEFT );
		$dist = 0;
		for ( $i = 0; $i < 64; $i++ ) {
			if ( $a[ $i ] !== $b[ $i ] ) {
				$dist++;
			}
		}
		return $dist;
	}

	public static function cosine_similarity( array $a, array $b ) {
		$dot = 0.0;
		$na = 0.0;
		$nb = 0.0;
		$len = min( count( $a ), count( $b ) );
		for ( $i = 0; $i < $len; $i++ ) {
			$av = (float) $a[ $i ];
			$bv = (float) $b[ $i ];
			$dot += $av * $bv;
			$na += $av * $av;
			$nb += $bv * $bv;
		}
		if ( $na <= 0 || $nb <= 0 ) {
			return 0.0;
		}
		return $dot / ( sqrt( $na ) * sqrt( $nb ) );
	}

	/**
	 * Fetch recent fingerprints for uniqueness comparison.
	 * When $only_existing_posts is true (default), only returns rows whose wp_post_id
	 * still exists in wp_posts (publish/draft). Avoids TOO_SIMILAR vs deleted posts after DB reset.
	 *
	 * @param int  $limit               Max number of rows.
	 * @param bool $only_existing_posts If true, filter to fingerprints linked to existing posts only.
	 * @return array<int, array>
	 */
	public static function get_recent_fingerprints( $limit = 50, $only_existing_posts = true ) {
		global $wpdb;
		$table  = DB::get_table( 'fingerprints' );
		$posts  = $wpdb->posts;
		$limit  = max( 1, (int) $limit );
		$status = (array) Settings::get( 'pg_uniqueness_post_statuses', [ 'publish', 'draft' ] );
		$status = array_values( array_filter( array_map( 'trim', $status ) ) );
		if ( empty( $status ) ) {
			$status = [ 'publish', 'draft' ];
		}
		$placeholders = implode( ',', array_fill( 0, count( $status ), '%s' ) );

		if ( $only_existing_posts ) {
			$sql = "SELECT f.id, f.wp_post_id, f.run_id, f.simhash, f.title, f.created_at
				FROM $table f
				INNER JOIN $posts p ON p.ID = f.wp_post_id AND p.post_status IN ($placeholders)
				WHERE f.wp_post_id IS NOT NULL
				ORDER BY f.id DESC LIMIT %d";
			return $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $status, [ $limit ] ) ), ARRAY_A );
		}

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT id, wp_post_id, run_id, simhash, title, created_at FROM $table ORDER BY id DESC LIMIT %d",
			$limit
		), ARRAY_A );
	}

	public static function get_recent_fingerprints_by_kind_category( $kinds, $category_slug, $limit = 1000 ) {
		global $wpdb;
		$table = DB::get_table( 'fingerprints' );
		$kinds = array_values( array_filter( array_map( 'sanitize_text_field', (array) $kinds ) ) );
		$limit = max( 1, (int) $limit );
		if ( empty( $kinds ) ) {
			return [];
		}
		$ph = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$args = $kinds;
		$sql = "SELECT id, wp_post_id, run_id, created_at, fp_kind, simhash64, len_words, lang, category_slug, title
			FROM $table WHERE fp_kind IN ($ph)";
		if ( $category_slug !== '' ) {
			$sql .= ' AND category_slug = %s';
			$args[] = $category_slug;
		}
		$sql .= ' ORDER BY created_at DESC LIMIT %d';
		$args[] = $limit;
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	public static function compute_embedding( $text, $model ) {
		if ( ! OpenAI::has_key() ) {
			return null;
		}
		$out = OpenAI::embeddings( [ $text ], $model, 60 );
		if ( ! empty( $out['error'] ) ) {
			return null;
		}
		$vecs = $out['vectors'] ?? [];
		return ! empty( $vecs[0] ) && is_array( $vecs[0] ) ? $vecs[0] : null;
	}

	public static function should_use_embeddings() {
		return (bool) Settings::get( 'enable_embeddings_uniqueness', true );
	}

	/**
	 * Reset similarity history: truncate fingerprints table so uniqueness_gate
	 * no longer compares against old runs (e.g. after DB reset or bulk delete).
	 * Logs the action.
	 *
	 * @return array{success: bool, message: string, rows_deleted: int}
	 */
	public static function reset_similarity_history() {
		global $wpdb;
		$table = DB::get_table( 'fingerprints' );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		$wpdb->query( "TRUNCATE TABLE $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( class_exists( 'PG\PostsGenerator\Logger' ) ) {
			\PG\PostsGenerator\Logger::log( 0, 'reset_similarity', 'Similarity history reset: ' . $count . ' fingerprint(s) removed', 'info' );
		}
		if ( class_exists( 'PG\PostsGenerator\VariationProfile' ) ) {
			\PG\PostsGenerator\VariationProfile::reset_history();
		}
		if ( class_exists( 'PG\PostsGenerator\SimilarityStore' ) ) {
			\PG\PostsGenerator\SimilarityStore::reset_outline_history();
		}
		return [
			'success'      => true,
			'message'      => __( 'Similarity history has been reset (fingerprints + outline history + variation profile history).', 'posts-generator' ),
			'rows_deleted' => $count,
		];
	}
}
