<?php
/**
 * The seven palette presets.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appearance;

/**
 * Spec "Appearance": each preset sets the brand colour (its derivatives come from Branding) and the warm surface
 * tint; status hues stay the design system's (ADR-043).
 */
final class Presets {

	public const DEFAULT = 'sage';

	public const CUSTOM = 'custom';

	/**
	 * Preset => brand and tint.
	 */
	private const COLOURS = array(
		'sage'       => array( '#1e6b4f', '#faf7f2' ),
		'rosewood'   => array( '#a3324f', '#fbf5f4' ),
		'terracotta' => array( '#b4532a', '#fbf6f1' ),
		'ocean'      => array( '#1f5f8b', '#f5f8fa' ),
		'plum'       => array( '#6b3a7a', '#f9f6fa' ),
		'honey'      => array( '#8a5a00', '#fbf8f0' ),
		'charcoal'   => array( '#2f3437', '#f7f7f6' ),
	);

	/**
	 * Preset id => label, in the spec's order.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'sage'       => __( 'Sage', 'logicweft-salon' ),
			'rosewood'   => __( 'Rosewood', 'logicweft-salon' ),
			'terracotta' => __( 'Terracotta', 'logicweft-salon' ),
			'ocean'      => __( 'Ocean', 'logicweft-salon' ),
			'plum'       => __( 'Plum', 'logicweft-salon' ),
			'honey'      => __( 'Honey', 'logicweft-salon' ),
			'charcoal'   => __( 'Charcoal', 'logicweft-salon' ),
		);
	}

	/**
	 * A preset's brand colour (Sage for an unknown id).
	 *
	 * @param string $preset Preset id.
	 */
	public static function brand( string $preset ): string {
		return ( self::COLOURS[ $preset ] ?? self::COLOURS[ self::DEFAULT ] )[0];
	}

	/**
	 * A preset's warm surface tint (Sage's for an unknown id or a custom colour).
	 *
	 * @param string $preset Preset id.
	 */
	public static function tint( string $preset ): string {
		return ( self::COLOURS[ $preset ] ?? self::COLOURS[ self::DEFAULT ] )[1];
	}

	/**
	 * Every preset: id => [brand, tint], for the admin preview.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function all(): array {
		return self::COLOURS;
	}
}
