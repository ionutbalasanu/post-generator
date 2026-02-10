<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Combinatorial idea generator: (zone × object × goal × constraint × season) for 50–200 unique ideas.
 */
final class IdeaGenerator {

	private static $axes = null;

	private static function get_axes() {
		if ( self::$axes !== null ) {
			return self::$axes;
		}
		$path = PG_POSTS_GENERATOR_PATH . 'assets/idea-axes.json';
		if ( file_exists( $path ) ) {
			$json = json_decode( file_get_contents( $path ), true );
			if ( is_array( $json ) && ! empty( $json ) ) {
				self::$axes = $json;
				return self::$axes;
			}
		}
		self::$axes = self::default_axes();
		return self::$axes;
	}

	private static function default_axes() {
		return [
			'categories' => [
				'curatenie'          => [ 'Curățenie', [ 'bucatarie', 'baie', 'living', 'dormitor', 'birou', 'geamuri', 'parchet', 'tapiterie' ] ],
				'organizare'          => [ 'Organizare', [ 'dulapuri', 'bucatarie', 'baie', 'documente', 'jucarii', 'haine', 'garaj' ] ],
				'retete'              => [ 'Rețete', [ 'mic dejun', 'ciorbe', 'salate', 'deserturi', 'aperitive', 'sosuri', 'bauturi' ] ],
				'gradinarit'          => [ 'Grădinărit', [ 'plante interior', 'balcon', 'gradina', 'ierburi', 'legume', 'trandafiri' ] ],
			],
			'constraints' => [ 'buget mic', '15 minute', 'fără cumpărături', 'cu copii', 'eco', 'rapid', 'weekend' ],
			'templates'   => [ '{{topic}} în {{constraint}}', '{{constraint}}: {{topic}}', '{{topic}} – ghid practic', 'Checklist: {{topic}}', '{{topic}} pentru începători' ],
		];
	}

	/**
	 * Generate up to $max ideas for a category (and optional subcategory).
	 *
	 * @param string $category    Category slug.
	 * @param string $subcategory Optional subcategory/zone.
	 * @param int    $max         Max ideas to return (default 100).
	 * @return array<array{seed: string, category: string, tags: string}>
	 */
	public static function generate( $category, $subcategory = '', $max = 100 ) {
		$axes = self::get_axes();
		$categories = $axes['categories'] ?? [];
		if ( ! isset( $categories[ $category ] ) ) {
			$category = 'curatenie';
		}
		$cat_data = $categories[ $category ];
		$cat_label = is_array( $cat_data ) ? $cat_data[0] : $category;
		$zones = is_array( $cat_data ) && isset( $cat_data[1] ) ? $cat_data[1] : [ $category ];
		$constraints = $axes['constraints'] ?? [ 'rapid', 'buget mic' ];
		$templates = $axes['templates'] ?? [ '{{topic}} – ghid practic' ];
		$seen = [];
		$out = [];
		$sub = $subcategory !== '' ? [ $subcategory ] : $zones;
		foreach ( array_slice( $sub, 0, 20 ) as $zone ) {
			foreach ( array_slice( $constraints, 0, 8 ) as $c ) {
				foreach ( $templates as $tpl ) {
					$topic = $zone . ' ' . $cat_label;
					$seed = str_replace( [ '{{topic}}', '{{constraint}}' ], [ $topic, $c ], $tpl );
					$seed = trim( preg_replace( '/\s+/', ' ', $seed ) );
					if ( $seed === '' || isset( $seen[ $seed ] ) ) {
						continue;
					}
					$seen[ $seed ] = true;
					$out[] = [
						'seed'     => $seed,
						'category' => $category,
						'tags'     => implode( ',', array_filter( [ $category, $zone, $c ] ) ),
					];
					if ( count( $out ) >= $max ) {
						return $out;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Get list of category slugs and labels for admin.
	 *
	 * @return array<string, string>
	 */
	public static function get_categories_for_select() {
		$axes = self::get_axes();
		$out = [];
		foreach ( $axes['categories'] ?? [] as $slug => $data ) {
			$out[ $slug ] = is_array( $data ) ? $data[0] : $slug;
		}
		return $out;
	}
}
