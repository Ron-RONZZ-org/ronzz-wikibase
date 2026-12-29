<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Spec;

/**
 * Builds the header block prepended to the raw content an LLM receives.
 *
 * Two uses:
 *  - a wiki page's `action=raw&templates=expand` response — wrapped in an
 *    HTML comment (`rawComment()`) so the wikitext stays valid; carries the
 *    token + usage instructions on access-gated fetches and the raw media
 *    link on File: pages;
 *  - the plain-text `Special:SourceText/raw/...` responses — the same
 *    lines joined without the comment wrapper (`lines()`).
 *
 * The lines are produced from injected messages (key + args → string) so the
 * class stays pure and unit-testable without MediaWiki.
 *
 * @license GPL-2.0-or-later
 */
final class LLMContextHeader {

	/**
	 * Assemble the header lines.
	 *
	 * Context keys (all optional, empty = omitted):
	 *  - `title`       the resource title (`File:X.jpg`), or '' to skip
	 *  - `mediaUrl`    the link to the raw file/media content
	 *  - `resourceUrl` the canonical resource URL (shown when tokenized)
	 *  - `token`       the access token value
	 *  - `expires`     the expiry label (UTC date-time), e.g. `2026-12-29 16:00`
	 *  - `validity`    the human lifetime label, e.g. `30 minutes`
	 *  - `examples`    list of concrete example URLs (curl calls)
	 *
	 * When `token` is empty and `mediaUrl` is not, the block is the File:
	 * media-link header only. When neither is present the result is empty.
	 *
	 * @param array{
	 *   title?:string,
	 *   mediaUrl?:string,
	 *   resourceUrl?:string,
	 *   token?:string,
	 *   expires?:string,
	 *   validity?:string,
	 *   examples?:string[]
	 * } $context
	 * @param callable(string, mixed...):string $message
	 * @return string[]
	 */
	public static function lines( array $context, callable $message ): array {
		$title = trim( (string)( $context['title'] ?? '' ) );
		$mediaUrl = trim( (string)( $context['mediaUrl'] ?? '' ) );
		$token = trim( (string)( $context['token'] ?? '' ) );
		if ( $token === '' && $mediaUrl === '' ) {
			return [];
		}

		$lines = [];
		if ( $title !== '' ) {
			$lines[] = (string)$message( 'libresciencetools-llmcontext-header-title', $title );
		}
		if ( $mediaUrl !== '' ) {
			$lines[] = (string)$message( 'libresciencetools-llmcontext-header-media', $mediaUrl );
		}
		if ( $token !== '' ) {
			$resourceUrl = trim( (string)( $context['resourceUrl'] ?? '' ) );
			if ( $resourceUrl !== '' ) {
				$lines[] = (string)$message(
					'libresciencetools-llmcontext-header-resource',
					$resourceUrl
				);
			}
			$lines[] = (string)$message(
				'libresciencetools-llmcontext-header-token',
				LLMContextToken::PARAM,
				$token
			);
			$validity = trim( (string)( $context['validity'] ?? '' ) );
			$expires = trim( (string)( $context['expires'] ?? '' ) );
			if ( $validity !== '' ) {
				if ( $expires !== '' ) {
					$lines[] = (string)$message(
						'libresciencetools-llmcontext-header-validity',
						$validity,
						$expires
					);
				} else {
					$lines[] = (string)$message(
						'libresciencetools-llmcontext-header-validity-noexpiry',
						$validity
					);
				}
			}
			$lines[] = (string)$message( 'libresciencetools-llmcontext-header-scope' );
			$examples = array_values( array_filter(
				array_map(
					static fn ( $url ): string => trim( (string)$url ),
					(array)( $context['examples'] ?? [] )
				),
				static fn ( string $url ): bool => $url !== ''
			) );
			if ( $examples !== [] ) {
				$lines[] = (string)$message( 'libresciencetools-llmcontext-header-examples' );
				foreach ( $examples as $url ) {
					$lines[] = (string)$message(
						'libresciencetools-llmcontext-header-example',
						$url
					);
				}
			}
		}
		return $lines;
	}

	/**
	 * The header wrapped in an HTML comment (for action=raw wikitext), with a
	 * trailing newline. Empty string when there is nothing to add.
	 *
	 * @param array<string,mixed> $context see lines()
	 * @param callable(string, mixed...):string $message
	 */
	public static function rawComment( array $context, callable $message ): string {
		$lines = self::lines( $context, $message );
		if ( $lines === [] ) {
			return '';
		}
		return "<!--\n" . implode( "\n", $lines ) . "\n-->\n";
	}
}
