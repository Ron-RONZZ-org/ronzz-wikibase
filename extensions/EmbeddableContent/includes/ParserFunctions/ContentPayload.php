<?php

declare( strict_types = 1 );

namespace EmbeddableContent\ParserFunctions;

use DataValues\MonolingualTextValue;
use DataValues\StringValue;
use EmbeddableContent\Content\Attribution;
use EmbeddableContent\Content\ContentWikitext;
use EmbeddableContent\Content\PayloadCodec;
use EmbeddableContent\EmbeddableContentConfig;
use MediaWiki\Parser\Parser;
use Wikibase\DataModel\Entity\EntityId;
use Wikibase\DataModel\Entity\EntityIdValue;
use Wikibase\DataModel\Entity\Item;
use Wikibase\DataModel\Entity\ItemId;
use Wikibase\DataModel\Snak\PropertyValueSnak;
use Wikibase\Repo\WikibaseRepo;

/**
 * `{{#content:}}` parser function — the on-wiki renderer for content-item
 * payloads (issue #6 §8 escalation, option A: escape-at-rest,
 * decode-at-render).
 *
 * Content items store their payload backslash-escaped (newlines, tabs,
 * carriage returns and backslashes encoded as `\n`, `\t`, `\r`, `\\` — the
 * wiki's string/monolingualtext values reject the raw whitespace). This
 * function decodes the payload and renders it as the SAME HTML fragment the
 * embed surfaces produce, so on-wiki pages show content faithfully:
 *
 *   `{{#content:Q1129}}` — the payload of the named content item
 *   `{{#content:}}`      — the current page's sitelinked item
 *
 * The function expands the payload into REGULAR WIKITEXT and lets the
 * consumer page handle formatting — it adds NO embed chrome (the reported
 * bug: the `.wb-embed` border rendered as a broken left line on an inline
 * math span). Quotations expand to their wikitext (wrap them in
 * `<blockquote>` on the page to quote them); math expands to a display
 * `$$…$$` span rendered by the instance's SimpleMathJax like every other
 * formula; code expands to a stock `<syntaxhighlight>` block. Quotations
 * expand to their wikitext followed by the attribution line (`-author,
 * ''[[Source:page|label]]''`, from the `attributed to` / `source`
 * statements) when they carry one. The parser
 * therefore parses the result in the page context — `[[File:…]]`, links,
 * `$…$` and tags all behave exactly as if written on the page.
 *
 * `{{#content:Q42|fr|en}}` renders the quotation's ORIGINAL (the base
 * `content text` claim) followed by one `'''fr translation:'''` block per
 * requested language from the item's `translation` property, or the
 * "{code} translation not found" message when that language has none. With
 * no language arguments the page language is negotiated over the base AND
 * the translations (the historical behaviour).
 *
 * The embed SURFACES (`Special:Embed`, `api.php?action=embed`,
 * `Special:QuotationsOf`) keep their framed `.wb-embed` rendering; this
 * function is the on-wiki, unformatted path.
 *
 * The kind is detected from the item's class (quotation / code / math); the
 * payload property id comes from the instance config, so no property ids are
 * hardcoded. A quotation's payload is monolingual text: the page language is
 * preferred, with the English term as fallback.
 *
 * The item page is registered as a parser-cache dependency (the
 * `{{#item-image:}}` pattern), so editing the item re-renders every page
 * showing its content.
 *
 * @license GPL-2.0-or-later
 */
final class ContentPayload {

	/** Site id of the local sitelink group (also hardcoded in Hooks.php). */
	private const SITE_ID = 'wikibase';

	/**
	 * @param EmbeddableContentConfig $config injected via the hook closure
	 * @param Parser $parser
	 * @param mixed[] $args optional first arg = an explicit item id
	 * @return array{text:string,noparse:bool,isHTML:bool}
	 */
	public static function onContent( EmbeddableContentConfig $config, Parser $parser, array $args ): array {
		$itemId = self::explicitItemId( $args );
		if ( $itemId === null ) {
			$title = $parser->getTitle();
			if ( $title === null || !$title->exists() || !$title->isContentPage() ) {
				return self::emptyResult();
			}
			$itemId = WikibaseRepo::getStore()->newSiteLinkStore()
				->getItemIdForLink( self::SITE_ID, $title->getPrefixedText() );
		}
		if ( $itemId === null ) {
			return self::emptyResult();
		}

		$entity = WikibaseRepo::getEntityLookup()->getEntity( $itemId );
		if ( !$entity instanceof Item ) {
			return self::emptyResult();
		}

		// Editing the item must re-render every page showing its content.
		self::registerCacheDependency( $parser, $itemId );

		$kind = self::kindOf( $entity, $config );
		if ( $kind === null ) {
			return self::emptyResult();
		}
		// A legal provision reuses the quotation payload property (`content
		// text`): its clause text is the base claim, the item's `translation`
		// claims are the added translations.
		$isLaw = ( $kind === 'law' );
		$payloadProperty = $isLaw
			? ( $config->payloadPropertyIds()['quotation'] ?? '' )
			: $config->payloadPropertyIds()[$kind];
		$languages = ContentArgs::languages( $args );

		if ( $kind === 'quotation' || $isLaw ) {
			// The ORIGINAL is the item's base `content text` claim (the text
			// entered at creation); each argument names an ADDITIONAL
			// translation language rendered below it. With no arguments the
			// page language is negotiated over the base AND the translations
			// (the pre-translations behaviour). A LAW is the exception: with
			// no arguments it renders the clause text followed by EVERY
			// available translation (the Source: page contract).
			$baseClaims = self::monolingualClaims( $entity, $payloadProperty );
			$translations = self::translationsFor( $entity, $config );
			$available = $baseClaims;
			foreach ( $translations as $code => $text ) {
				if ( !array_key_exists( $code, $available ) ) {
					$available[$code] = $text;
				}
			}
			if ( $available === [] ) {
				return self::emptyResult();
			}
			$baseText = reset( $baseClaims );
			$originalText = ( ( $isLaw || $languages !== [] ) && is_string( $baseText ) && $baseText !== '' )
				? $baseText
				: self::negotiateText( $available, $parser );
			if ( $originalText === '' ) {
				return self::emptyResult();
			}
			$lawAttribution = '';
			if ( $isLaw ) {
				$law = Attribution::law(
					$entity,
					$config,
					WikibaseRepo::getEntityLookup(),
					static function ( string $key, ...$args ): string {
						return wfMessage( $key, ...$args )->inContentLanguage()->text();
					}
				);
				$lawAttribution = Attribution::lawWikitext( $law );
				if ( $law['parentId'] !== null ) {
					self::registerEntityDependency( $parser, $law['parentId'] );
				}
				$wikitext = ContentWikitext::quotation( $originalText );
			} else {
				$wikitext = ContentWikitext::quotation(
					$originalText,
					self::quotationAttribution( $entity, $config, $parser )
				);
			}
			// The requested translation languages: the explicit arguments,
			// or — for a law with no arguments — every stored translation.
			$requested = $isLaw && $languages === [] ? array_keys( $translations ) : $languages;
			if ( $requested !== [] ) {
				$blocks = [];
				foreach ( $requested as $code ) {
					$blocks[] = [
						'header' => $parser->msg( 'embeddablecontent-content-translation-header', $code )->text(),
						'text' => $translations[$code] ?? null,
						'notFound' => $parser->msg( 'embeddablecontent-content-translation-notfound', $code )->text(),
					];
				}
				$wikitext .= "\n\n" . ContentWikitext::quotationTranslations( $blocks );
			}
			// A legal provision's attribution line follows the clause and all
			// translations (the quotation attribution stays before them).
			if ( $isLaw && $lawAttribution !== '' ) {
				$wikitext .= "\n\n" . $lawAttribution;
			}
		} else {
			$text = self::stringPayload( $entity, $payloadProperty );
			if ( $text === '' ) {
				return self::emptyResult();
			}
			switch ( $kind ) {
				case 'code':
					$wikitext = ContentWikitext::code(
						$text,
						self::lexerFor( $entity, $config )
					);
					break;
				case 'math':
					// The pre-content note (rich wikitext) renders above the
					// expression, the post-content note below it.
					// {{#content:Q42|noNote}} suppresses BOTH; noPreNote /
					// noPostNote suppress one each.
					$noAll = ContentArgs::noNote( $args );
					$preNote = ( $noAll || ContentArgs::noPreNote( $args ) )
						? '' : self::preNoteFor( $entity, $config );
					$note = ( $noAll || ContentArgs::noPostNote( $args ) )
						? '' : self::noteFor( $entity, $config );
					$wikitext = ContentWikitext::math(
						$text,
						$preNote,
						$note,
						self::contentIsWikitext( $entity, $config )
					);
					break;
				default:
					return self::emptyResult();
			}
		}

		// noparse=false + isHTML=false: the parser expands the returned text
		// as WIKITEXT (the default is noparse=TRUE, which would render links
		// and [[File:…]] literally). Same contract as the sibling parser
		// functions ({{#source-access:}}, {{#item-image:}}, …).
		return [ 'text' => $wikitext, 'noparse' => false, 'isHTML' => false ];
	}

	/** @return array{text:string,noparse:bool,isHTML:bool} */
	private static function emptyResult(): array {
		return [ 'text' => '', 'noparse' => false, 'isHTML' => false ];
	}

	/**
	 * Explicit item id from the first function argument, or null when the
	 * argument is absent or not an item id.
	 *
	 * @param mixed[] $args
	 */
	private static function explicitItemId( array $args ): ?ItemId {
		$arg = trim( (string)( $args[0] ?? '' ) );
		if ( $arg === '' ) {
			return null;
		}
		try {
			$id = WikibaseRepo::getEntityIdParser()->parse( $arg );
			return $id instanceof ItemId ? $id : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The content kind the item is classified under, or null. The `law`
	 * source class is accepted too (its clause text renders through the
	 * monolingual quotation path) — see onContent().
	 */
	private static function kindOf( Item $item, EmbeddableContentConfig $config ): ?string {
		$instanceOf = $config->instanceOfPropertyId();
		$classIds = $config->classIds();
		$lawClass = $config->lawClass();
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $instanceOf
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( !$value instanceof EntityIdValue ) {
				continue;
			}
			$classId = $value->getEntityId()->getSerialization();
			if ( $lawClass !== null && $classId === $lawClass ) {
				return 'law';
			}
			$kind = array_search( $classId, $classIds, true );
			if ( $kind !== false ) {
				return $kind;
			}
		}
		return null;
	}

	/**
	 * The plain (language-less) string payload of a code/math item.
	 */
	private static function stringPayload( Item $item, string $property ): string {
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $property
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof StringValue ) {
				return PayloadCodec::decode( $value->getValue() );
			}
		}
		return '';
	}

	/**
	 * All monolingual claims of a property, language => decoded text, in
	 * statement order (the quotation base is the first entry).
	 *
	 * @return array<string,string>
	 */
	private static function monolingualClaims( Item $item, string $property ): array {
		$out = [];
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $property
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof MonolingualTextValue ) {
				$out[$value->getLanguageCode()] = PayloadCodec::decode( $value->getText() );
			}
		}
		return $out;
	}

	/**
	 * The quotation's added translations, language => decoded text, or an
	 * empty map when the instance has no translation vocabulary.
	 *
	 * @return array<string,string>
	 */
	private static function translationsFor( Item $item, EmbeddableContentConfig $config ): array {
		$property = $config->translationPropertyId();
		return $property === null ? [] : self::monolingualClaims( $item, $property );
	}

	/**
	 * Negotiates the display text over an available {language: text} map:
	 * the page language, then `en`, then the first entry (the historical
	 * `{{#content:}}` order).
	 *
	 * @param array<string,string> $available
	 */
	private static function negotiateText( array $available, Parser $parser ): string {
		if ( $available === [] ) {
			return '';
		}
		$pageLanguage = $parser->getTargetLanguage()?->getCode() ?? 'en';
		if ( isset( $available[$pageLanguage] ) ) {
			return $available[$pageLanguage];
		}
		if ( isset( $available['en'] ) ) {
			return $available['en'];
		}
		return (string)reset( $available );
	}

	/**
	 * The item's POST-content note (math items): the decoded wikitext of the
	 * `note` property, or '' when the item carries none / the instance has no
	 * note vocabulary.
	 */
	private static function noteFor( Item $item, EmbeddableContentConfig $config ): string {
		return self::stringPropertyText( $item, $config->notePropertyId() );
	}

	/**
	 * The item's PRE-content note (math items): the decoded wikitext of the
	 * `preNote` property, or '' when the item carries none / the instance has
	 * no pre-note vocabulary.
	 */
	private static function preNoteFor( Item $item, EmbeddableContentConfig $config ): string {
		return self::stringPropertyText( $item, $config->preNotePropertyId() );
	}

	/**
	 * Whether the item's content is free wikitext (the `content is wikitext`
	 * marker, value "yes") rather than LaTeX.
	 */
	private static function contentIsWikitext( Item $item, EmbeddableContentConfig $config ): bool {
		$propertyId = $config->contentIsWikitextPropertyId();
		if ( $propertyId === null ) {
			return false;
		}
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $propertyId
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof StringValue ) {
				return in_array(
					strtolower( trim( $value->getValue() ) ),
					[ 'yes', '1', 'true' ],
					true
				);
			}
		}
		return false;
	}

	/**
	 * The decoded text of one string property (the first claim), or '' when
	 * the property is absent / unconfigured.
	 */
	private static function stringPropertyText( Item $item, ?string $propertyId ): string {
		if ( $propertyId === null ) {
			return '';
		}
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $propertyId
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof StringValue ) {
				return PayloadCodec::decode( $value->getValue() );
			}
		}
		return '';
	}

	/**
	 * The attribution line for a quotation: `-author, ''source''`. Authors
	 * are the `attributed to` entities rendered as their plain English
	 * label; sources are the `source` entities rendered italic and linked
	 * to their classic page (`''[[Source:Beloved (Book)|Beloved]]''`), or
	 * the plain italic label when the item has no page. Empty when the item
	 * carries neither statement. The resolution is shared with the embed
	 * preview (Content/ProvenanceWikitext).
	 */
	private static function quotationAttribution(
		Item $item,
		EmbeddableContentConfig $config,
		Parser $parser
	): string {
		self::registerEntityDependencies(
			$parser,
			Attribution::quotationDependencyIds( $item, $config )
		);
		return Attribution::quotationWikitext( $item, $config, WikibaseRepo::getEntityLookup() );
	}

	/**
	 * Best-effort parser-cache dependency on each item page (editing the
	 * author/source re-renders every consumer). A malformed id or a
	 * registration failure never breaks the parse.
	 *
	 * @param string[] $itemIds
	 */
	private static function registerEntityDependencies( Parser $parser, array $itemIds ): void {
		foreach ( $itemIds as $itemId ) {
			self::registerEntityDependency( $parser, $itemId );
		}
	}

	/**
	 * Best-effort parser-cache dependency on an item page (editing the
	 * author/source re-renders every consumer). A malformed id or a
	 * registration failure never breaks the parse.
	 */
	private static function registerEntityDependency( Parser $parser, string $itemId ): void {
		try {
			self::registerCacheDependency( $parser, new ItemId( $itemId ) );
		} catch ( \Throwable $e ) {
			// Best-effort: a cache dependency must never break the parse.
		}
	}

	/** The Pygments lexer for the item's programming-language statement. */
	private static function lexerFor( Item $item, EmbeddableContentConfig $config ): string {
		$programmingLanguage = $config->programmingLanguagePropertyId();
		foreach ( $item->getStatements() as $statement ) {
			$snak = $statement->getMainSnak();
			if ( !$snak instanceof PropertyValueSnak
				|| $snak->getPropertyId()->getSerialization() !== $programmingLanguage
			) {
				continue;
			}
			$value = $snak->getDataValue();
			if ( $value instanceof EntityIdValue ) {
				$lexer = $config->lexerForItemId( $value->getEntityId()->getSerialization() );
				if ( $lexer !== null ) {
					return $lexer;
				}
			}
		}
		return 'text';
	}

	/**
	 * Parser-cache dependency on the item page (the `{{#item-image:}}`
	 * pattern): ParserOutput::addTemplate() makes RefreshLinksJob re-parse
	 * this page when the item is edited.
	 */
	private static function registerCacheDependency( Parser $parser, EntityId $itemId ): void {
		$services = \MediaWiki\MediaWikiServices::getInstance();
		$title = WikibaseRepo::getEntityTitleStoreLookup( $services )->getTitleForId( $itemId );
		if ( $title === null || !$title->exists() ) {
			return;
		}
		$revId = \EmbeddableContent\Spec\LatestRevision::id( WikibaseRepo::getEntityRevisionLookup( $services ), $itemId );
		$parser->getOutput()->addTemplate( $title, $title->getArticleID(), $revId );
	}
}
