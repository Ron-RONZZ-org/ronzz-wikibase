<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\FindReplace;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\JobQueue\Job as JobParent;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\User\UserFactory;
use Wikimedia\ScopedCallback;

/**
 * One bulk replacement on one page. The selected occurrence indices are
 * re-found on the current revision and only those whose matched text still
 * equals the saved text are replaced; a page edited in the meantime is
 * skipped rather than guessed at.
 *
 * @license GPL-2.0-or-later
 */
class Job extends JobParent {

	public function __construct(
		$command,
		$params,
		private readonly WikiPageFactory $wikiPageFactory,
		private readonly UserFactory $userFactory,
		private readonly PermissionManager $permissionManager,
	) {
		parent::__construct( 'findReplace', $params );
	}

	public function run(): bool {
		$user = $this->userFactory->newFromId( (int)( $this->params['user_id'] ?? 0 ) );
		if ( !$user->isRegistered() ) {
			$this->error = 'findReplace: the user is not registered';
			return false;
		}
		if ( $this->title === null ) {
			$this->error = 'findReplace: invalid title';
			return false;
		}
		if ( !$this->permissionManager->userCan( 'findreplace-bulk', $user, $this->title ) ) {
			$this->error = 'findReplace: permission no longer valid';
			return true;
		}
		if ( isset( $this->params['session'] ) ) {
			$callback = \MediaWiki\Context\RequestContext::importScopedSession( $this->params['session'] );
			$this->addTeardownCallback( static function () use ( &$callback ) {
				ScopedCallback::consume( $callback );
			} );
		}

		$wikiPage = $this->wikiPageFactory->newFromTitle( $this->title );
		$revision = $wikiPage->getRevisionRecord();
		if ( $revision === null ) {
			$this->error = 'findReplace: no revision';
			return false;
		}
		$content = $revision->getContent( \MediaWiki\Revision\SlotRecord::MAIN );
		if ( !$content instanceof \MediaWiki\Content\TextContent ) {
			$this->error = 'findReplace: not text content';
			return false;
		}
		$text = $content->getText();
		$matches = Matcher::find(
			$text,
			(string)$this->params['term'],
			(bool)$this->params['regex'],
			(bool)$this->params['ignore_case'],
			(int)$this->params['fuzzy']
		);
		$selected = $this->params['selected'] ?? [];
		$replacements = [];
		foreach ( $selected as $entry ) {
			$index = (int)$entry[0];
			$expected = (string)$entry[1];
			if ( !isset( $matches[$index] ) || $matches[$index]['matched'] !== $expected ) {
				continue;
			}
			$new = Matcher::replacementFor(
				$matches[$index]['matched'],
				(string)$this->params['term'],
				(string)$this->params['replacement'],
				(bool)$this->params['auto_case']
			);
			if ( $new === null ) {
				continue;
			}
			$replacements[] = [ $matches[$index], $new ];
		}
		if ( $replacements === [] ) {
			return true;
		}
		// Apply from the end so earlier offsets stay valid.
		usort( $replacements, static fn ( array $a, array $b ): int => $b[0]['start'] <=> $a[0]['start'] );
		foreach ( $replacements as [ $match, $new ] ) {
			$text = substr_replace( $text, $new, $match['start'], $match['length'] );
		}
		$updater = $wikiPage->newPageUpdater( $user );
		$updater->setContent(
			\MediaWiki\Revision\SlotRecord::MAIN,
			ContentHandler::makeContent( $text, $this->title, $content->getModel() )
		);
		$summary = CommentStoreComment::newUnsavedComment(
			(string)( $this->params['edit_summary'] ?? 'Find and replace' )
		);
		$updater->saveRevision( $summary, EDIT_MINOR );
		return true;
	}
}
