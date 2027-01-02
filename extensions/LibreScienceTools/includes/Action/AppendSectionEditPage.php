<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Action;

use LibreScienceTools\Spec\AppendSectionText;
use LibreScienceTools\Spec\SectionSummary;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\TextContent;
use MediaWiki\EditPage\EditPage;
use MediaWiki\EditPage\NotDirectlyEditableException;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Article;
use MediaWiki\Title\Title;

/**
 * The editor behind `?action=appendsection` — core's own `EditPage`, so the
 * "Add section" / "Add section below" flows render the EXACT built-in edit
 * surface (wikitext toolbar, server-rendered Preview and Show changes,
 * summary, watch, edit-conflict handling, AbuseFilter/edit filters). The only
 * intentional difference from a normal edit is the missing "This is a minor
 * edit" checkbox.
 *
 * Append semantics are supplied through two focused overrides:
 *  - `getContentObject()` returns an EMPTY content object, so the text box
 *    starts blank (the contributor types only the new block);
 *  - `toEditContent()` assembles the page the editor diffs and saves — the
 *    current wikitext with the typed block appended to the page end, or to
 *    the end (below) / start (above) of the target section. The PREVIEW
 *    deliberately sees only the typed block (the section being added),
 *    matching core's section editor.
 *
 * The target section rides the `wbsection` request parameter (not core's
 * `section`, which must stay empty so `EditPage` treats this as a whole-page
 * edit) and the placement rides `wbplacement` (`below` default, `above`);
 * `getActionURL()` carries both across the POST.
 *
 * @license GPL-2.0-or-later
 */
class AppendSectionEditPage extends EditPage {

	/** The section to target (0 = the page end). */
	private int $targetSection;

	/** Placement relative to the target section: `below` or `above`. */
	private string $placement;

	public function __construct( Article $article, int $targetSection, string $placement = 'below' ) {
		parent::__construct( $article );
		$this->targetSection = max( 0, $targetSection );
		$this->placement = $this->targetSection > 0 && $placement === 'above' ? 'above' : 'below';
	}

	/**
	 * The content box starts EMPTY: the full page text is assembled lazily in
	 * `toEditContent()` (used by preview, diff and save), never shown.
	 *
	 * @param mixed $defaultContent
	 * @return \MediaWiki\Content\Content
	 */
	protected function getContentObject( $defaultContent = null ) {
		$handler = MediaWikiServices::getInstance()
			->getContentHandlerFactory()
			->getContentHandler( $this->contentModel );
		return $handler->makeEmptyContent();
	}

	/**
	 * The edit content every render/save path reads. `EditPage` calls this
	 * for the Preview, the Show-changes diff and the save (with
	 * `$this->section` empty, core's `replaceSectionAtRev( '' )` passes the
	 * assembled text straight through).
	 *
	 * PREVIEW shows ONLY the typed block — the section being added — never
	 * the assembled whole page. Core's section editor previews the edited
	 * section alone for the same reason; showing the full article here made
	 * "Show preview" on the page-level "Add section" button (and on every
	 * per-heading "Add section below" control) render the entire page.
	 *
	 * The diff and the save still receive the assembled page: the save must
	 * append the block, and the diff must compare against the current page.
	 *
	 * @param string|false|null $text the text box content
	 * @return \MediaWiki\Content\Content|false|null
	 */
	protected function toEditContent( $text ) {
		if ( $text === false || $text === null ) {
			return $text;
		}
		if ( $this->preview && !$this->diff ) {
			return parent::toEditContent( (string)$text );
		}
		$current = $this->getCurrentContent();
		if ( !$current instanceof TextContent ) {
			throw new NotDirectlyEditableException(
				'the section append editor requires a text content model'
			);
		}
		return parent::toEditContent( $this->assemble( $current, (string)$text ) );
	}

	/**
	 * The built-in edit form minus the "This is a minor edit" checkbox — the
	 * single intended UX difference from an ordinary edit.
	 */
	public function getCheckboxesDefinition( $values ) {
		$checkboxes = parent::getCheckboxesDefinition( $values );
		unset( $checkboxes['wpMinoredit'] );
		return $checkboxes;
	}

	/**
	 * Post back to the append action (core's `EditPage` posts to
	 * `action=submit`), carrying the target section under `wbsection` so it is
	 * preserved across the POST without colliding with core's own `section`.
	 */
	protected function getActionURL( Title $title ) {
		$params = [ 'action' => 'appendsection' ];
		if ( $this->targetSection > 0 ) {
			$params['wbsection'] = (string)$this->targetSection;
			if ( $this->placement === 'above' ) {
				$params['wbplacement'] = 'above';
			}
		}
		return $title->getLocalURL( $params );
	}

	/**
	 * Label the flow "Add section" / "Add section below" / "Add section
	 * above" instead of "Editing".
	 */
	public function setHeaders() {
		parent::setHeaders();
		$key = 'libresciencetools-appendsection-title';
		if ( $this->targetSection > 0 ) {
			$key = $this->placement === 'above'
				? 'libresciencetools-appendsection-above-title'
				: 'libresciencetools-appendsection-below-title';
		}
		$this->getContext()->getOutput()->setPageTitleMsg(
			$this->getContext()->msg( $key, $this->getTitle()->getPrefixedText() )
		);
	}

	/**
	 * Keep the auto-inferred Summary: with a blank Summary the revision
	 * comment defaults to the section-edit convention built from the topmost
	 * heading of the typed block (see Spec\SectionSummary).
	 *
	 * On a successful save, also point the post-edit redirect at the newly
	 * added section: core's `EditPage` only derives a `sectionanchor` for its
	 * own `section=new` / `section=<n>` saves, while this action posts a
	 * whole-page edit (`section` stays empty) — so a plain append used to
	 * land at the top of the view page. The anchor comes from the typed
	 * block's topmost heading; when the block has no heading, the target
	 * section's own heading is used instead. A page-end append with no
	 * heading has no anchor (there is nothing to focus).
	 */
	public function attemptSave( &$resultDetails = false ) {
		if ( trim( $this->summary ) === '' ) {
			$this->summary = SectionSummary::infer( $this->textbox1 )
				?? $this->getContext()
					->msg( 'libresciencetools-appendsection-summary-default' )
					->inContentLanguage()
					->text();
		}
		// Capture the TYPED block before core saves: `internalAttemptSave()`
		// replaces `$this->textbox1` with the assembled whole-page text, so
		// reading it afterwards would pick the page's first heading instead of
		// the section just added.
		$addedHeading = SectionSummary::topmostHeading( (string)$this->textbox1 );
		$status = parent::attemptSave( $resultDetails );
		// `sectionanchor` is only present on the success paths; never invent
		// one for an error/preview render.
		if ( is_array( $resultDetails ) && array_key_exists( 'sectionanchor', $resultDetails ) ) {
			$anchor = $this->addedSectionAnchor( $addedHeading );
			if ( $anchor !== '' ) {
				$resultDetails['sectionanchor'] = $anchor;
			}
		}
		return $status;
	}

	/**
	 * The redirect fragment of the section the contributor just added, in the
	 * form core uses for post-edit redirects (`#` + urlencoded anchor).
	 * Returns '' when no heading can be resolved (a page-end append without a
	 * heading).
	 */
	private function addedSectionAnchor( ?string $heading ): string {
		if ( $heading === null && $this->targetSection > 0 ) {
			$current = $this->getCurrentContent();
			if ( $current instanceof TextContent ) {
				$section = $current->getSection( $this->targetSection );
				if ( $section instanceof TextContent ) {
					$heading = SectionSummary::topmostHeading( $section->getText() );
				}
			}
		}
		if ( ( $heading === null || $heading === '' ) && $this->targetSection === 0 ) {
			// Page-level append with no heading: the block landed at the page
			// end, so scroll to the last existing section rather than the top.
			$current = $this->getCurrentContent();
			if ( $current instanceof TextContent ) {
				$heading = SectionSummary::lastHeading( $current->getText() );
			}
		}
		if ( $heading === null || $heading === '' ) {
			return '';
		}
		$name = MediaWikiServices::getInstance()
			->getParserFactory()
			->getMainInstance()
			->guessSectionNameFromWikiText( $heading );
		// Core's PageEditingHelper::guessSectionName urlencodes the fragment
		// for HTTP redirects (Chrome double-escapes an unencoded one).
		return '#' . urlencode( mb_substr( $name, 1 ) );
	}

	/**
	 * The new full-page wikitext: append to the page end, or to the end
	 * (below) / start (above) of the target section. A target section that
	 * vanished while the form was open (a racing edit) degrades to a page-end
	 * append, with a warning.
	 */
	private function assemble( TextContent $current, string $added ): string {
		if ( $this->targetSection <= 0 || !$this->getArticle()->getPage()->supportsSections() ) {
			return AppendSectionText::append( $current->getText(), $added );
		}
		$section = $current->getSection( $this->targetSection );
		if ( !$section instanceof TextContent ) {
			LoggerFactory::getInstance( 'LibreScienceTools' )->warning(
				'AppendSectionEditPage: section {section} vanished on {title}; appending to the page end',
				[
					'section' => $this->targetSection,
					'title' => $this->getTitle()->getPrefixedText(),
				]
			);
			return AppendSectionText::append( $current->getText(), $added );
		}
		$sectionText = $this->placement === 'above'
			? AppendSectionText::prepend( $section->getText(), $added )
			: AppendSectionText::append( $section->getText(), $added );
		$with = ContentHandler::makeContent( $sectionText, $this->getTitle() );
		$replaced = $current->replaceSection( $this->targetSection, $with );
		if ( !$replaced instanceof TextContent ) {
			return AppendSectionText::append( $current->getText(), $added );
		}
		return $replaced->getText();
	}
}
