<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\RawHtmlSandboxRenderer;

use MediaWiki\Title\Title;

/**
 * One kind of wiki page whose content is a complete HTML document (or a
 * document script library) served in the sandboxed frame.
 *
 * Extensions register rules through the `RawHtmlSandboxRendererRegisterRules`
 * hook; the renderer itself knows no namespace.
 *
 * @license GPL-2.0-or-later
 */
interface DocumentRule {

	/** The namespace this rule applies to (used for namespace-implied URLs). */
	public function namespaceId(): int;

	/** Whether the title is a document of this rule. */
	public function matches( Title $title ): bool;

	/** The MIME type served for the title. */
	public function mimeFor( Title $title ): string;

	/** The page the "info" link (full-size tab, page view) points at. */
	public function infoTitle( Title $title ): Title;

	/** Localised label of the info/page link. */
	public function pageLinkLabel(): string;

}
