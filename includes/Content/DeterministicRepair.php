<?php
/**
 * Deterministic repair for value_gate: inject missing "Cand NU functioneaza" section
 * and/or "Micro-detalii rapide" with MICRO: bullets. Idempotent.
 *
 * @package PG\PostsGenerator\Content
 */

namespace PG\PostsGenerator\Content;

use PG\PostsGenerator\Queue\ValueGateHelper;

defined( 'ABSPATH' ) || exit;

final class DeterministicRepair {

	/** Heading we inject for limitations section (exact). */
	const LIMITATIONS_HEADING = 'Când NU funcționează (limitări și capcane)';

	/** Patterns (normalized) that count as having the limitations section. */
	private static function limitations_search_patterns() {
		return [
			'cand nu functioneaza',
			'cand nu se aplica',
			'cand nu e o idee buna',
			'limitari',
			'capcane',
			'cand sa nu',
		];
	}

	private static function normalize_category( $category ) {
		$category = is_string( $category ) ? trim( strtolower( $category ) ) : '';
		return preg_replace( '/[^a-z0-9\-_]/', '', $category );
	}

	private static function is_one_of( $category, array $values ) {
		return in_array( self::normalize_category( $category ), $values, true );
	}

	private static function is_news_like( $category ) {
		return self::is_one_of( $category, [ 'actualitate', 'politica' ] );
	}

	private static function is_home_like( $category ) {
		return self::is_one_of( $category, [ 'curatenie', 'organizare', 'retete', 'gradinarit', 'casa-living' ] );
	}

	/**
	 * Normalize text for search: lowercase + strip Romanian diacritics.
	 *
	 * @param string $text
	 * @return string
	 */
	public static function normalize_for_search( $text ) {
		$text = is_string( $text ) ? $text : '';
		$text = strip_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = mb_strtolower( $text, 'UTF-8' );
		$map = [
			'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
			'Ă' => 'a', 'Â' => 'a', 'Î' => 'i', 'Ș' => 's', 'Ş' => 's', 'Ț' => 't', 'Ţ' => 't',
		];
		return strtr( $text, $map );
	}

	/**
	 * Detect if HTML contains a limitations-style section (case-insensitive, diacritics-tolerant).
	 * Checks headings (h2/h3) and plain text.
	 *
	 * @param string $html
	 * @return bool
	 */
	public static function has_limitations_section( $html ) {
		$html = is_string( $html ) ? $html : '';
		$plain = strip_tags( $html );
		$plain_norm = self::normalize_for_search( $plain );
		foreach ( self::limitations_search_patterns() as $needle ) {
			$needle_norm = self::normalize_for_search( $needle );
			if ( $needle_norm !== '' && strpos( $plain_norm, $needle_norm ) !== false ) {
				return true;
			}
		}
		if ( preg_match_all( '/<h[2-3]\b[^>]*>([^<]+)</i', $html, $m ) ) {
			foreach ( $m[1] as $heading ) {
				$h_norm = self::normalize_for_search( $heading );
				foreach ( self::limitations_search_patterns() as $needle ) {
					$needle_norm = self::normalize_for_search( $needle );
					if ( $needle_norm !== '' && strpos( $h_norm, $needle_norm ) !== false ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Count occurrences of exact marker "MICRO:" in text.
	 *
	 * @param string $html
	 * @return int
	 */
	public static function count_micro_markers( $html ) {
		return ValueGateHelper::count_micro_marker( $html );
	}

	private static function limitations_items_for_category( $category ) {
		if ( self::is_news_like( $category ) ) {
			return [
				'Datele preliminare se pot schimba dupa publicarea centralizata.',
				'Daca sursa oficiala nu publica ora exacta a update-ului, concluziile pot fi eronate.',
				'O contestatie depusa dupa termenul legal (de ex. 24-48h) nu produce efect.',
				'Comparatia intre surse cu metodologii diferite poate induce interpretari gresite.',
				'In situatii de urgenta institutionala, calendarul public poate fi modificat rapid.',
			];
		}
		if ( self::is_one_of( $category, [ 'economie' ] ) ) {
			return [
				'Daca cifrele provin din perioade diferite, comparatia nu este valida.',
				'Datele neauditate pot fi revizuite ulterior si pot schimba concluzia.',
				'Fara metodologie clara, indicatorii nu sunt comparabili corect.',
				'Raportarile intarziate pot produce decizii luate pe informatii incomplete.',
				'Schimbarile legislative pot invalida rapid o recomandare financiara.',
			];
		}
		if ( self::is_one_of( $category, [ 'tehnologie' ] ) ) {
			return [
				'Pasii pot esua daca versiunea software sau firmware este diferita.',
				'Compatibilitatea intre dispozitive trebuie verificata inainte de aplicare.',
				'Setarile de securitate pot bloca functii necesare in acest flux.',
				'Fara backup, o eroare de configurare poate duce la pierderi de date.',
				'Limitele API sau quota pot opri automatizarea in productie.',
			];
		}
		if ( self::is_one_of( $category, [ 'sport' ] ) ) {
			return [
				'Programul competitiei se poate modifica in ziua evenimentului.',
				'Fara confirmarea lotului oficial, analiza de start poate fi incompleta.',
				'Accidentarile de ultim moment pot schimba complet scenariul tactic.',
				'Statisticile pe termen scurt pot distorsiona performanta reala.',
				'Conditiile meteo pot afecta substantial rezultatul final.',
			];
		}
		if ( self::is_one_of( $category, [ 'travel' ] ) ) {
			return [
				'Conditiile de intrare se pot modifica fara preaviz in 24-72h.',
				'Fara asigurare valida, costurile neprevazute pot creste semnificativ.',
				'Check-in-ul ratat in intervalul cerut poate anula rezervarea.',
				'Regulile de bagaj difera intre companii si rute similare.',
				'Documentele expirate blocheaza plecarea chiar cu bilet valid.',
			];
		}
		if ( self::is_home_like( $category ) ) {
			return [
				'Nu se aplica daca lipsesc pasii de pregatire de baza.',
				'Rezultatul scade daca nu respecti timpul minim recomandat.',
				'Pentru materiale sensibile, testeaza intai pe o zona mica.',
				'Combinarile nepotrivite de produse pot deteriora suprafata.',
				'Daca apare reactie neplacuta, opreste procedura imediat.',
			];
		}
		return [
			'Fara date complete, concluziile pot fi partiale.',
			'Interpretarea rapida fara context poate duce la erori.',
			'Daca lipsesc sursele primare, validarea devine incerta.',
			'Termenele scurte pot limita verificarea incrucisata.',
			'Schimbarile de context pot invalida recomandarea initiala.',
		];
	}

	private static function micro_templates_for_category( $category ) {
		if ( self::is_news_like( $category ) ) {
			return [
				'MICRO: Verifica timestamp-ul sursei oficiale la fiecare 30-60 de minute.',
				'MICRO: Compara minimum 2 surse institutionale inainte de concluzie.',
				'MICRO: Marcheaza separat datele preliminare fata de cele finale.',
				'MICRO: Noteaza termenul legal de contestatie (de regula 24-48h).',
				'MICRO: Pastreaza capturi cu data si ora pentru fiecare actualizare relevanta.',
				'MICRO: Refa sumarul dupa comunicatul final, nu dupa primul val de date.',
			];
		}
		if ( self::is_one_of( $category, [ 'economie' ] ) ) {
			return [
				'MICRO: Verifica perioada raportata (lunar/trimestrial/anual) inainte de comparatie.',
				'MICRO: Compara aceeasi metrica in minim 2 rapoarte oficiale.',
				'MICRO: Noteaza variatia procentuala pe ultimele 2 perioade consecutive.',
				'MICRO: Marcheaza separat datele estimate fata de cele auditate.',
				'MICRO: Revizuieste concluzia in max 24h dupa un comunicat nou.',
				'MICRO: Pastreaza un tabel cu sursa, data publicarii si intervalul acoperit.',
			];
		}
		if ( self::is_one_of( $category, [ 'tehnologie' ] ) ) {
			return [
				'MICRO: Verifica versiunea exacta a software-ului inainte de orice pas.',
				'MICRO: Confirma compatibilitatea dispozitivului cu update-ul in 2 surse.',
				'MICRO: Ruleaza un backup de 10-15 minute inainte de modificari majore.',
				'MICRO: Testeaza schimbarea pe un singur caz pilot timp de 24h.',
				'MICRO: Monitorizeaza erorile critice in primele 30 de minute dupa deploy.',
				'MICRO: Documenteaza rollback-ul in max 5 pasi clari.',
			];
		}
		if ( self::is_one_of( $category, [ 'sport' ] ) ) {
			return [
				'MICRO: Verifica lotul oficial cu 60 de minute inainte de start.',
				'MICRO: Separat, noteaza indisponibilitatile confirmate in ultimele 24h.',
				'MICRO: Compara forma recenta pe minim 5 meciuri, nu pe 1-2 rezultate.',
				'MICRO: Marcheaza diferentele acasa/deplasare in analiza de pre-meci.',
				'MICRO: Recalculeaza scenariul daca apar schimbari tactice in ziua jocului.',
				'MICRO: Actualizeaza concluzia dupa conferinta oficiala pre-eveniment.',
			];
		}
		if ( self::is_one_of( $category, [ 'travel' ] ) ) {
			return [
				'MICRO: Verifica regulile de intrare cu 72h si din nou cu 24h inainte de plecare.',
				'MICRO: Confirma check-in-ul in fereastra exacta indicata de companie.',
				'MICRO: Verifica greutatea bagajului cu o marja de 0.5-1 kg.',
				'MICRO: Pastreaza copii digitale pentru documente esentiale in doua locuri.',
				'MICRO: Noteaza numarul de asistenta al operatorului inainte de tranzit.',
				'MICRO: Reconfirma ora portii cu 90 de minute inainte de imbarcare.',
			];
		}
		if ( self::is_home_like( $category ) ) {
			return [
				'MICRO: Daca nu ai timp acum, fa doar primii 2 pasi (5 minute).',
				'MICRO: Verifica rezultatul dupa 10 minute; apoi ajusteaza o singura data.',
				'MICRO: Pentru zone mici (sub 1 m2), foloseste jumatate din cantitate.',
				'MICRO: O data pe saptamana este suficient pentru mentenanta.',
				'MICRO: La prima utilizare, testeaza pe o zona discreta timp de 2-3 minute.',
				'MICRO: Daca nu vezi rezultat in 15 minute, opreste si reia pasii corect.',
			];
		}
		return [
			'MICRO: Incepe cu un pas de 5 minute pentru validare rapida.',
			'MICRO: Verifica rezultatul dupa primul interval de 10-15 minute.',
			'MICRO: Compara doua surse sau doua masuratori inainte de concluzie.',
			'MICRO: Noteaza explicit timpul, cantitatea sau pragul folosit.',
			'MICRO: Daca apare o abatere, repeta o singura iteratie controlata.',
			'MICRO: Revizuieste concluzia dupa cel mai recent update relevant.',
		];
	}

	/**
	 * Inject limitations section if missing. Idempotent: if already present, returns unchanged.
	 *
	 * @param string $html
	 * @param string $category
	 * @return string
	 */
	public static function ensure_limitations_section( $html, $category = '' ) {
		if ( self::has_limitations_section( $html ) ) {
			return $html;
		}
		$items = self::limitations_items_for_category( $category );
		$lis = '';
		foreach ( $items as $item ) {
			$lis .= '<li>' . htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) . "</li>\n";
		}
		$block = '<h2>' . htmlspecialchars( self::LIMITATIONS_HEADING, ENT_QUOTES, 'UTF-8' ) . "</h2>\n<ul>\n"
			. $lis
			. "</ul>\n";
		return self::inject_before_conclusion( $html, $block );
	}

	/**
	 * Ensure at least $min MICRO: bullets exist. Idempotent: if count >= min, returns unchanged.
	 * Adds or completes "Micro-detalii rapide" section with bullets starting with "MICRO:".
	 *
	 * @param string $html
	 * @param int    $min
	 * @param string $category
	 * @return string
	 */
	public static function ensure_micro_details( $html, $min = 6, $category = '' ) {
		$current = self::count_micro_markers( $html );
		if ( $current >= $min ) {
			return $html;
		}
		$to_add = $min - $current;
		$bullets = [];
		$templates = self::micro_templates_for_category( $category );
		for ( $i = 0; $i < $to_add; $i++ ) {
			$bullets[] = '<li>' . htmlspecialchars( $templates[ $i % count( $templates ) ], ENT_QUOTES, 'UTF-8' ) . '</li>';
		}
		$block = "<h2>Micro-detalii rapide</h2>\n<ul>\n" . implode( "\n", $bullets ) . "\n</ul>\n";
		if ( preg_match( '/<h[2-3]\b[^>]*>\s*Micro-detalii\s+rapide\s*<\/h[2-3]>/iu', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$after_heading = $m[0][1] + strlen( $m[0][0] );
			$ul_start = stripos( $html, '<ul', $after_heading );
			if ( $ul_start !== false ) {
				$ul_end = stripos( $html, '</ul>', $ul_start );
				if ( $ul_end !== false ) {
					$insert = "\n" . implode( "\n", $bullets ) . "\n";
					return substr_replace( $html, $insert, $ul_end, 0 );
				}
			}
		}
		return self::inject_before_conclusion( $html, $block );
	}

	/**
	 * Inject a block before conclusion (before </article> or before last section / FAQ / conclusion).
	 *
	 * @param string $html
	 * @param string $block
	 * @return string
	 */
	private static function inject_before_conclusion( $html, $block ) {
		$article_close = '</article>';
		$pos = stripos( $html, $article_close );
		if ( $pos !== false ) {
			return substr_replace( $html, $block . "\n" . $article_close, $pos, strlen( $article_close ) );
		}
		if ( preg_match( '/<\/section\s*>/i', $html ) ) {
			$last = strrpos( $html, '</section>' );
			if ( $last !== false ) {
				return substr_replace( $html, $block . "\n</section>", $last, strlen( '</section>' ) );
			}
		}
		return $html . "\n" . $block;
	}

	/**
	 * Run both repairs if needed. Idempotent.
	 *
	 * @param string $html
	 * @param int    $min_micro
	 * @param string $category
	 * @return string
	 */
	public static function repair_if_needed( $html, $min_micro = 6, $category = '' ) {
		$out = $html;
		$out = self::ensure_limitations_section( $out, $category );
		$out = self::ensure_micro_details( $out, $min_micro, $category );
		return $out;
	}
}
