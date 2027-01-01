<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\Animations\Spec;

/**
 * Validates an Animation test manifest (name-keyed cases; the runner itself
 * always enforces the implicit baseline checks). Pure PHP, unit-tested.
 *
 * @license GPL-2.0-or-later
 */
final class AnimationTestManifest {

	public const MAX_CASES = 20;
	public const MAX_STEPS = 40;
	public const STEP_VERBS = [
		'click', 'press', 'evaluate', 'waitForMs', 'drag', 'resize',
		'emulateMedia', 'reload', 'screenshot',
	];

	/** @param mixed $manifest decoded JSON */
	public static function validate( $manifest ): ?string {
		if ( !is_array( $manifest ) ) {
			return 'the test manifest must be a JSON object';
		}
		if ( ( $manifest['version'] ?? null ) !== 1 ) {
			return 'the test manifest version must be 1';
		}
		if ( isset( $manifest['viewport'] ) && (
			!is_array( $manifest['viewport'] ) || count( $manifest['viewport'] ) !== 2
		) ) {
			return 'viewport must be [width, height]';
		}
		$cases = $manifest['cases'] ?? null;
		if ( !is_array( $cases ) ) {
			return 'cases must be an array';
		}
		if ( count( $cases ) > self::MAX_CASES ) {
			return 'at most ' . self::MAX_CASES . ' cases';
		}
		$seen = [];
		foreach ( array_values( $cases ) as $i => $case ) {
			if ( !is_array( $case ) || !is_string( $case['name'] ?? null ) || trim( $case['name'] ) === '' ) {
				return "case {$i}: name is required";
			}
			$name = trim( $case['name'] );
			if ( isset( $seen[$name] ) ) {
				return "case {$name}: duplicate name";
			}
			$seen[$name] = true;
			if ( !is_array( $case['steps'] ?? null ) || count( $case['steps'] ) === 0 ) {
				return "case {$name}: steps are required";
			}
			if ( count( $case['steps'] ) > self::MAX_STEPS ) {
				return "case {$name}: at most " . self::MAX_STEPS . ' steps';
			}
			foreach ( array_values( $case['steps'] ) as $j => $step ) {
				if ( !is_array( $step ) ) {
					return "case {$name} step {$j}: a step must be an object";
				}
				$hasVerb = false;
				foreach ( self::STEP_VERBS as $verb ) {
					if ( array_key_exists( $verb, $step ) ) {
						$hasVerb = true;
						break;
					}
				}
				if ( !$hasVerb ) {
					return "case {$name} step {$j}: unknown or missing verb; allowed: "
						. implode( ', ', self::STEP_VERBS );
				}
				if ( isset( $step['evaluate'] ) && !is_string( $step['evaluate'] ) ) {
					return "case {$name} step {$j}: evaluate must be a string";
				}
				if ( isset( $step['click'] ) && !is_string( $step['click'] ) ) {
					return "case {$name} step {$j}: click must be a CSS selector";
				}
			}
		}
		return null;
	}

}
