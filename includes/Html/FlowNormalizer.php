<?php
namespace PG\PostsGenerator\Html;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes HTML flow: merge short consecutive paragraphs, remove empty ones.
 * Does not touch lists, tables, or headings.
 */
final class FlowNormalizer {

	/** Min length (chars) for a paragraph to be kept separate; shorter ones are merged. */
	const SHORT_PARAGRAPH_THRESHOLD = 120;

	/**
	 * Normalize HTML: combine consecutive short <p> into one, remove empty <p>.
	 *
	 * @param string $html Raw HTML (e.g. article content).
	 * @return string Normalized HTML.
	 */
	public static function normalize( $html ) {
		if ( ! is_string( $html ) || trim( $html ) === '' ) {
			return $html;
		}
		$html = self::remove_empty_paragraphs( $html );
		$html = self::normalize_micro_section( $html );
		if ( ! \PG\PostsGenerator\Settings::get( 'enable_flow_dom_merge', false ) ) {
			return $html;
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return $html;
		}
		$html = self::merge_short_paragraphs_dom( $html );
		return $html;
	}

	/**
	 * If "Micro-detalii rapide" (or similar) is followed by <p>MICRO: ...</p> lines, convert to <ul><li>... <!--MICRO--></li></ul> and strip "MICRO:" prefix for QA.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function normalize_micro_section( $html ) {
		// Match optional H2/H3 "Micro-detalii..." then one or more <p> that start with "MICRO:" (case-sensitive as in prompt).
		if ( ! preg_match( '/<h[23][^>]*>\s*Micro-detalii\s*(?:rapide)?\s*<\/h[23]>/ui', $html ) ) {
			return $html;
		}
		$pattern = '/<p(\s[^>]*)?>\s*MICRO:\s*([\s\S]*?)<\/p>/u';
		$html = preg_replace_callback( $pattern, function ( $m ) {
			$inner = trim( $m[2] );
			if ( strpos( $inner, '<!--MICRO-->' ) === false ) {
				$inner .= ' <!--MICRO-->';
			}
			return '<li>' . $inner . '</li>';
		}, $html );
		// Wrap consecutive <li> that contain <!--MICRO--> and follow "Micro-detalii" heading in <ul>.
		$html = preg_replace( '/(<h[23][^>]*>.*?Micro-detalii.*?<\/h[23]>)\s*((?:<li>[\s\S]*?<!--MICRO-->[\s\S]*?<\/li>\s*)+)/ui', '$1<ul>$2</ul>', $html );
		return $html;
	}

	/**
	 * Remove empty or whitespace-only <p>...</p>.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function remove_empty_paragraphs( $html ) {
		return preg_replace( '/<p(\s[^>]*)?>\s*<\/p>/ui', '', $html );
	}

	/**
	 * Merge consecutive short <p> using DOM. Preserves structure (ul/ol/table/headings untouched).
	 *
	 * @param string $html
	 * @return string
	 */
	private static function merge_short_paragraphs_dom( $html ) {
		$threshold = self::SHORT_PARAGRAPH_THRESHOLD;
		$wrap = '<div class="pg-flow-root">' . $html . '</div>';
		$prev = libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $wrap, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$root = $doc->getElementsByTagName( 'div' )->item( 0 );
		if ( ! $root ) {
			return $html;
		}
		self::merge_short_paragraphs_in_element( $doc, $root, $threshold );
		$out = $doc->saveHTML( $root );
		if ( $out === false ) {
			return $html;
		}
		// Remove wrapper div.
		$out = preg_replace( '/^\s*<div[^>]*class="pg-flow-root"[^>]*>/', '', $out );
		$out = preg_replace( '/<\/div>\s*$/', '', $out );
		return $out;
	}

	/**
	 * Recursively process element: merge consecutive short <p> among direct children.
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMNode     $parent
	 * @param int          $threshold
	 */
	private static function merge_short_paragraphs_in_element( \DOMDocument $doc, \DOMNode $parent, $threshold ) {
		$children = [];
		for ( $n = $parent->firstChild; $n; $n = $n->nextSibling ) {
			$children[] = $n;
		}
		$i = 0;
		while ( $i < count( $children ) ) {
			$node = $children[ $i ];
			if ( $node->nodeType !== XML_ELEMENT_NODE ) {
				$i++;
				continue;
			}
			$tag = strtolower( $node->nodeName );
			if ( in_array( $tag, [ 'ul', 'ol', 'table', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'section', 'article' ], true ) ) {
				self::merge_short_paragraphs_in_element( $doc, $node, $threshold );
				$i++;
				continue;
			}
			if ( $tag !== 'p' ) {
				$i++;
				continue;
			}
			$text_len = strlen( trim( $node->textContent ) );
			if ( $text_len >= $threshold ) {
				$i++;
				continue;
			}
			// Collect following consecutive short <p> (direct siblings).
			$to_merge = [ $node ];
			$j = $i + 1;
			while ( $j < count( $children ) ) {
				$next = $children[ $j ];
				if ( $next->nodeType !== XML_ELEMENT_NODE || strtolower( $next->nodeName ) !== 'p' ) {
					break;
				}
				$next_len = strlen( trim( $next->textContent ) );
				if ( $next_len >= $threshold ) {
					break;
				}
				$to_merge[] = $next;
				$j++;
			}
			if ( count( $to_merge ) < 2 ) {
				$i++;
				continue;
			}
			// Merge: get inner HTML of each, join with space, put in first <p>, remove rest.
			$first = $to_merge[0];
			$parts = [];
			foreach ( $to_merge as $p_node ) {
				$inner = '';
				for ( $c = $p_node->firstChild; $c; $c = $c->nextSibling ) {
					$inner .= $doc->saveHTML( $c );
				}
				$parts[] = trim( $inner );
			}
			$merged_inner = implode( ' ', $parts );
			while ( $first->firstChild ) {
				$first->removeChild( $first->firstChild );
			}
			$tmp = new \DOMDocument();
			@$tmp->loadHTML( '<?xml encoding="utf-8" ?><html><body>' . $merged_inner . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			$body = $tmp->getElementsByTagName( 'body' )->item( 0 );
			if ( $body ) {
				while ( $body->firstChild ) {
					$first->appendChild( $doc->importNode( $body->firstChild, true ) );
				}
			} else {
				$first->appendChild( $doc->createTextNode( $merged_inner ) );
			}
			for ( $k = 1; $k < count( $to_merge ); $k++ ) {
				$parent->removeChild( $to_merge[ $k ] );
			}
			// Rebuild children list after removal.
			$children = [];
			for ( $n = $parent->firstChild; $n; $n = $n->nextSibling ) {
				$children[] = $n;
			}
			$i++;
		}
	}
}
