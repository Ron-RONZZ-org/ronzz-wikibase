<?php
use MediaWiki\Html\Html;
use MediaWiki\Parser\Sanitizer;
class SimpleMathJaxHooks {
	private static $useChem;
	private static $wrapDisplaystyle;
	private static $enableHtmlAttributes;

	public static function onParserFirstCallInit( Parser $parser ) {
		global $wgOut;

		$config = self::buildConfig( (int)$wgOut->getRevisionId() );
		self::$useChem = $config["wgSmjUseChem"];
		self::$wrapDisplaystyle = $config["wgSmjWrapDisplaystyle"];
		self::$enableHtmlAttributes = $config["wgSmjEnableHtmlAttributes"];

		// Client config vars are exported on every parse: parser-less
		// consumers that parse a rich fragment and collect ParserOutput
		// modules (Special:Embed / Special:QuotationsOf via RichTextRenderer)
		// rely on them being on the request OutputPage. Content pages also
		// get them in onOutputPageParserOutput when a renderer is loaded.
		$clientConfigVars = [ "wgSmjUseCdn", "wgSmjDirectMathJax", "wgSmjUseChem",
			"wgSmjDisplayMath", "wgSmjExtraInlineMath", "wgSmjIgnoreHtmlClass",
			"wgSmjScale", "wgSmjEnableMenu", "wgSmjDisplayAlign" ];
		foreach ( $clientConfigVars as $varname ) {
			$wgOut->addJsConfigVars( $varname, $config[$varname] );
		}

		// Instance local patch (dual-track math renderer, 2026-12): module
		// loading moved to onOutputPageParserOutput so the chosen renderer is
		// picked per request (reader preference, not parser-cache state) and
		// only loaded on pages that actually contain math. See VENDORED.md.
		$parser->setHook( 'math', __CLASS__ . '::renderMath' );
		if( self::$useChem ) $parser->setHook( 'chem', __CLASS__ . '::renderChem' );
	}

	/**
	 * Build the SimpleMathJax client config for the given revision, applying
	 * $wgSmjConfigByRevision overrides.
	 *
	 * @param int $revisionId
	 * @return array<string,mixed>
	 */
	private static function buildConfig( int $revisionId ): array {
		global $wgSmjUseCdn, $wgSmjUseChem, $wgSmjDirectMathJax, $wgSmjEnableMenu,
			$wgSmjDisplayMath, $wgSmjExtraInlineMath, $wgSmjIgnoreHtmlClass,
			$wgSmjScale, $wgSmjDisplayAlign, $wgSmjWrapDisplaystyle,
			$wgSmjEnableHtmlAttributes, $wgSmjConfigByRevision;

		$config = [
			"wgSmjUseCdn" => $wgSmjUseCdn,
			"wgSmjUseChem" => $wgSmjUseChem,
			"wgSmjDirectMathJax" => $wgSmjDirectMathJax,
			"wgSmjDisplayMath" => $wgSmjDisplayMath,
			"wgSmjExtraInlineMath" => $wgSmjExtraInlineMath,
			"wgSmjIgnoreHtmlClass" => $wgSmjIgnoreHtmlClass,
			"wgSmjScale" => $wgSmjScale,
			"wgSmjEnableMenu" => $wgSmjEnableMenu,
			"wgSmjDisplayAlign" => $wgSmjDisplayAlign,
			"wgSmjWrapDisplaystyle" => $wgSmjWrapDisplaystyle,
			"wgSmjEnableHtmlAttributes" => $wgSmjEnableHtmlAttributes,
		];

		foreach ( $wgSmjConfigByRevision as $confset ) {
			if ( $revisionId == 0 ) break;
			if ( !isset( $confset["upto"] ) && !isset( $confset["since"] ) ) continue;
			if ( isset( $confset["upto"] ) && $confset["upto"] < $revisionId ) continue;
			if ( isset( $confset["since"] ) && $confset["since"] > $revisionId ) continue;
			foreach ( array_keys( $config ) as $varname ) {
				if ( array_key_exists( $varname, $confset ) ) $config[$varname] = $confset[$varname];
			}
		}

		return $config;
	}

	/** Export the SimpleMathJax client config vars to the OutputPage. */
	private static function exportClientConfig( \MediaWiki\Output\OutputPage $out ): void {
		$config = self::buildConfig( (int)$out->getRevisionId() );
		$clientConfigVars = [ "wgSmjUseCdn", "wgSmjDirectMathJax", "wgSmjUseChem",
			"wgSmjDisplayMath", "wgSmjExtraInlineMath", "wgSmjIgnoreHtmlClass",
			"wgSmjScale", "wgSmjEnableMenu", "wgSmjDisplayAlign" ];
		foreach ( $clientConfigVars as $varname ) {
			$out->addJsConfigVars( $varname, $config[$varname] );
		}
	}

	/**
	 * Per-request renderer module selection (instance local patch): runs for
	 * every parser output added to an OutputPage (including parser-cache hits)
	 * and asks the `SimpleMathJaxResourceModules` hook which module(s) to load
	 * when the page has math. With no hook handler, the default remains the
	 * MathJax module. Pages without math load no renderer.
	 *
	 * @param \MediaWiki\Output\OutputPage $out
	 * @param \MediaWiki\Parser\ParserOutput $parserOutput
	 */
	public static function onOutputPageParserOutput( $out, $parserOutput ): void {
		global $wgSmjDirectMathJax, $wgSmjDisableNamespaces, $wgSmjDisablePages;

		if ( $wgSmjDirectMathJax === 'none' ) {
			return;
		}
		if ( !$parserOutput->getExtensionData( 'smj-has-math' ) ) {
			return;
		}
		$title = $out->getTitle();
		if ( $title === null ) {
			return;
		}
		if ( in_array( $title->getPrefixedText(), $wgSmjDisablePages, true ) ) {
			return;
		}
		if ( in_array( $title->getNamespace(), $wgSmjDisableNamespaces, true ) ) {
			return;
		}

		$modules = [];
		\MediaWiki\MediaWikiServices::getInstance()->getHookContainer()->run(
			'SimpleMathJaxResourceModules',
			[ $title, $out->getUser(), $parserOutput, &$modules ]
		);
		$modules = array_values( array_filter( array_map( 'strval', (array)$modules ) ) );
		if ( $modules === [] ) {
			$modules = [ 'ext.SimpleMathJax' ];
		}
		foreach ( $modules as $module ) {
			$out->addModules( $module );
		}
		self::exportClientConfig( $out );
	}

	public static function renderMath($tex, array $args, Parser $parser, PPFrame $frame ) {
		$parserOutput = $parser->getOutput();
		$parserOutput->setExtensionData( 'smj-has-math', true );
		if( !self::$enableHtmlAttributes ) $args = [];
		if( isset($args["chem"]) ) {
			$parserOutput->setJsConfigVar( "wgSmjPreloadChem", true );
		}
		if( isset($args["inline-block"]) ) {
			if( isset($args["display"]) ) {
				return self::renderError('SimpleMathJax: Do not use the inline-block attribute and the display attribute together on the same element.');
			}
			$tex = "\\displaystyle{ $tex }";
		} else if( !isset($args["display"]) ) {
			if( self::$wrapDisplaystyle ) $tex = "\\displaystyle{ $tex }";
		} else switch ($args["display"]) {
			case "":
				break;
			case "inline":
				$tex = "\\textstyle{ $tex }";
				break;
			case "block":
				break;
			default:
				return self::renderError('SimpleMathJax: Invalid attribute value: display="' . $args["display"] . '"');
		}
		return self::renderTex($tex, $parser, $args);
	}

	public static function renderChem($tex, array $args, Parser $parser, PPFrame $frame ) {
		$parserOutput = $parser->getOutput();
		$parserOutput->setExtensionData( 'smj-has-math', true );
		$parserOutput->setJsConfigVar( "wgSmjPreloadChem", true );
		if( !self::$enableHtmlAttributes ) $args = [];
		return self::renderTex("\\ce{ $tex }", $parser, $args);
	}

	private static function renderTex($tex, $parser, $args) {

		$hookContainer = MediaWiki\MediaWikiServices::getInstance()->getHookContainer();
		$attributes = [ "style" => "opacity:.5", "class" => "" ];
		$inherit_tags = [ "class", "id", "title", "lang", "dir" ];
		$validatedAttribs = Sanitizer::validateAttributes( $args, array_fill_keys( $inherit_tags, true ) );
		$attributes = array_merge( $attributes, $validatedAttribs );

		$hookContainer->run( "SimpleMathJaxAttributes", [ &$attributes, $tex, $args ] );
		if( !isset($attributes["smj-debug"]) && !isset($args["smj-debug"]) ) {
			$attributes["class"] .= " smj-container";
		}

		if( isset($args["display"]) && $args["display"] == "block" ) {
			$element = Html::Element( "span", $attributes, "\\begin{displaymjx}{$tex}\\end{displaymjx}" );
		} else {
			$element = Html::Element( "span", $attributes, "[math]{$tex}[/math]" );
		}
		return [$element, 'markerType'=>'nowiki'];
	}

	private static function renderError($str) {
		$attributes = [ "class" => "error texerror" ];
		$element = Html::Element( "strong", $attributes, $str );
		return [$element, 'markerType'=>'nowiki'];
	}

	/**
	 * Protect '' / ''' runs inside MathJax-delimited math from MediaWiki's
	 * wikitext emphasis parsing (InternalParseBeforeLinks runs after
	 * nowiki/tag stripping but before handleAllQuotes, so code blocks are
	 * already markers and prose italics is still to come). In TeX, '' and
	 * ''' are primes (y'', f'''(x)); without this guard the parser inserts
	 * <i>/<b> inside the delimited text, splitting it so MathJax cannot find
	 * the closing delimiter (dangling $ then swallows prose as math).
	 *
	 * Runs only when direct $…$/$$…$$ parsing is enabled (mode 'full'/'env');
	 * in 'none' mode MathJax handles only <math>/<chem> tags, whose content
	 * is already protected from wikitext parsing.
	 *
	 * The same pass also normalizes multiline DISPLAY math: MathJax 3 renders
	 * a top-level `\\` as a space (not a line break), so a `$$a \\ b$$` span
	 * whose content carries a top-level `\\` is wrapped in
	 * `\begin{gathered}…\end{gathered}` (SimpleMathJaxMultiline) — the
	 * standard LaTeX multiline form then renders as authored.
	 */
	public static function onInternalParseBeforeLinks( $parser, &$text, $stripState ) {
		global $wgSmjDirectMathJax, $wgSmjDisplayMath, $wgSmjExtraInlineMath;

		if ( $wgSmjDirectMathJax === 'none' ) {
			return;
		}

		$text = SimpleMathJaxMultiline::wrapMultilineDisplayMath( $text, $wgSmjDisplayMath );

		// Protect raw `|` inside math from the table parser (handleTables runs
		// right after this hook): a pipe on a cell line is taken as the
		// attribute/content separator, so `$|\theta|$` in a wikitable cell
		// would split the cell and break the math. The strip marker is
		// restored to `|` before MathJax runs.
		$text = SimpleMathJaxQuotes::protectPipesInMath(
			$text,
			static function ( $pipe ) use ( $parser ) {
				return $parser->insertStripItem( $pipe );
			},
			$wgSmjExtraInlineMath,
			$wgSmjDisplayMath,
			true, // processEscapes — $wgSmjDirectMathJax 'full'
			true  // \begin…\end environments
		);

		$text = SimpleMathJaxQuotes::protectQuotesInMath(
			$text,
			static function ( $run ) use ( $parser ) {
				return $parser->insertStripItem( $run );
			},
			$wgSmjExtraInlineMath,
			$wgSmjDisplayMath,
			true, // processEscapes — $wgSmjDirectMathJax 'full'
			true  // \begin…\end environments
		);

		// Page-level flags for the dual-track renderer / module selection.
		$parserOutput = $parser->getOutput();
		if ( SimpleMathJaxFeatures::hasMath( $text ) ) {
			$parserOutput->setExtensionData( 'smj-has-math', true );
		}
		if ( SimpleMathJaxFeatures::isKatexIncompatible( $text ) ) {
			$parserOutput->setExtensionData( 'smj-katex-incompatible', true );
		}
	}
}
