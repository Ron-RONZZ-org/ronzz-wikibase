<?php

declare( strict_types = 1 );

namespace EmbeddableContent\PageEntity;

/** Tiny generic helpers for HTML-document page content. */
final class HtmlMeta {

	public static function looksLikeHtml( string $content ): bool {
		return stripos( substr( $content, 0, 16384 ), '<html' ) !== false;
	}

	public static function description( string $content ): ?string {
		$head = substr( $content, 0, 16384 );
		if ( preg_match_all( '~<meta\b([^>]*)>~i', $head, $tags ) === 0 ) {
			return null;
		}
		foreach ( $tags[1] as $attributes ) {
			if ( preg_match( '~\bname\s*=\s*(["\'])(.*?)\1~i', $attributes, $name ) !== 1
				|| strcasecmp( trim( $name[2] ), 'description' ) !== 0
			) {
				continue;
			}
			if ( preg_match( '~\bcontent\s*=\s*(["\'])(.*?)\1~i', $attributes, $value ) !== 1 ) {
				return null;
			}
			$text = trim( html_entity_decode( $value[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return $text === '' ? null : mb_substr( $text, 0, 2000 );
		}
		return null;
	}

}
