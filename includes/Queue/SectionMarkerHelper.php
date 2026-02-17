<?php
namespace PG\PostsGenerator\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SectionMarkerHelper {
	const LIMITATIONS_MARKER = '<!--PG:LIMITATIONS-->';
	const MICRO_MARKER = '<!--PG:MICRO-->';

	private static function normalize_category( $category ) {
		$cat = is_string( $category ) ? trim( strtolower( $category ) ) : '';
		return $cat;
	}

	public static function extract_marked_block( $html, $marker_name ) {
		$result = [ 'found' => false, 'block' => '', 'start' => 0, 'end' => 0 ];
		$html = is_string( $html ) ? $html : '';
		$marker_name = strtoupper( trim( (string) $marker_name ) );
		if ( $html === '' || $marker_name === '' ) {
			return $result;
		}
		$marker = '<!--PG:' . $marker_name . '-->';
		$start = stripos( $html, $marker );
		if ( $start === false ) {
			return $result;
		}
		$after_start = $start + strlen( $marker );
		$next_marker = stripos( $html, '<!--PG:', $after_start );
		$article_end = stripos( $html, '</article>', $after_start );
		$end = strlen( $html );
		if ( $next_marker !== false ) {
			$end = $next_marker;
		}
		if ( $article_end !== false && $article_end < $end ) {
			$end = $article_end;
		}
		if ( $end <= $start ) {
			$end = strlen( $html );
		}
		$result['found'] = true;
		$result['start'] = $start;
		$result['end'] = $end;
		$result['block'] = substr( $html, $start, $end - $start );
		return $result;
	}

	private static function insert_marker_before_heading( $html, $marker, $heading_pattern ) {
		$inserted = false;
		$out = preg_replace_callback(
			$heading_pattern,
			function( $m ) use ( $marker, &$inserted ) {
				if ( $inserted ) {
					return $m[0];
				}
				$inserted = true;
				return $marker . "\n" . $m[0];
			},
			$html,
			1
		);
		return [ 'html' => ( is_string( $out ) ? $out : $html ), 'inserted' => $inserted ];
	}

	private static function append_fallback_block( $html, $marker, $block_html ) {
		$article_end = stripos( $html, '</article>' );
		if ( $article_end === false ) {
			return rtrim( $html ) . "\n\n" . $marker . "\n" . $block_html . "\n";
		}
		return substr_replace( $html, "\n\n" . $marker . "\n" . $block_html . "\n", $article_end, 0 );
	}

	private static function limitations_items( $category ) {
		$category = self::normalize_category( $category );
		if ( $category === 'economie' ) {
			return [
				'Cand oferta are conditii ascunse in contract, comparatia rapida poate fi incompleta.',
				'Daca datele din factura nu sunt actualizate in ultimele 30 de zile, concluzia poate fi gresita.',
				'Cand furnizorul modifica structura costurilor, estimarea trebuie refacuta integral.',
				'Daca lipsesc documentele de reconciliere, verificarea ramane orientativa.',
			];
		}
		return [
			'Cand datele de intrare sunt incomplete, recomandarile raman orientative.',
			'Daca termenii contractuali se schimba, pasii trebuie recalculati.',
			'Cand apar exceptii institutionale, verificarea standard nu este suficienta.',
			'Daca sursele sunt neactualizate, concluzia poate deveni inexacta.',
		];
	}

	private static function micro_items( $category ) {
		$category = self::normalize_category( $category );
		if ( $category === 'economie' ) {
			return [
				'MICRO: Verifica factura in 10 minute si noteaza separat tariful activ.',
				'MICRO: Compara cel putin 2 oferte in acelasi interval de 24 ore.',
				'MICRO: Daca observi diferenta peste 5%, recalculeaza costul lunar.',
				'MICRO: Revizuieste clauzele de penalizare in maxim 15 minute.',
				'MICRO: Pastreaza un tabel cu 3 coloane: pret, termen, conditii.',
				'MICRO: Reia verificarea la fiecare 30 zile pentru a evita surprize.',
			];
		}
		return [
			'MICRO: Fa o verificare rapida in 10 minute inainte de decizia finala.',
			'MICRO: Compara 2 variante in acelasi interval de 24 ore.',
			'MICRO: Daca apare o diferenta mare, recalculeaza inca o data in 15 minute.',
			'MICRO: Noteaza concluziile intr-un tabel scurt cu 3 randuri.',
			'MICRO: Revino asupra datelor la 7 zile pentru confirmare.',
			'MICRO: Daca exista neclaritati, marcheaza punctele de risc in 5 minute.',
		];
	}

	private static function limitations_block_html( $category ) {
		$items = self::limitations_items( $category );
		$html = "<h2>Cand NU functioneaza (limitari si capcane)</h2>\n<ul>";
		foreach ( $items as $item ) {
			$html .= "\n<li>" . htmlspecialchars( $item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</li>';
		}
		$html .= "\n</ul>";
		return $html;
	}

	private static function micro_block_html( $category ) {
		$items = self::micro_items( $category );
		$html = "<h2>Micro-detalii rapide</h2>\n<ul>";
		foreach ( $items as $item ) {
			$html .= "\n<li>" . htmlspecialchars( $item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</li>';
		}
		$html .= "\n</ul>";
		return $html;
	}

	public static function ensure_markers( $html, $category = '', $append_missing_sections = false ) {
		$out = is_string( $html ) ? $html : '';
		$category = self::normalize_category( $category );
		$added = [ 'limitations' => false, 'micro' => false ];

		if ( stripos( $out, self::LIMITATIONS_MARKER ) === false ) {
			$res = self::insert_marker_before_heading(
				$out,
				self::LIMITATIONS_MARKER,
				'/<h[23]\b[^>]*>[^<]*(?:C[aâ]nd\s+NU\s+func[tț]ioneaz[aă]|Limit[aă]ri(?:\s+si\s+capcane)?)[^<]*<\/h[23]>/iu'
			);
			$out = $res['html'];
			if ( ! $res['inserted'] && $append_missing_sections ) {
				$out = self::append_fallback_block( $out, self::LIMITATIONS_MARKER, self::limitations_block_html( $category ) );
				$added['limitations'] = true;
			}
		}

		if ( stripos( $out, self::MICRO_MARKER ) === false ) {
			$res = self::insert_marker_before_heading(
				$out,
				self::MICRO_MARKER,
				'/<h[23]\b[^>]*>[^<]*Micro[\-\s]detalii\s+rapide[^<]*<\/h[23]>/iu'
			);
			$out = $res['html'];
			if ( ! $res['inserted'] && $append_missing_sections ) {
				$out = self::append_fallback_block( $out, self::MICRO_MARKER, self::micro_block_html( $category ) );
				$added['micro'] = true;
			}
		}

		return [ 'html' => $out, 'added' => $added ];
	}
}
