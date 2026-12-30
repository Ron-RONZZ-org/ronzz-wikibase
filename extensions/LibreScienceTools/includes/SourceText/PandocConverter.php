<?php

declare( strict_types = 1 );

namespace LibreScienceTools\SourceText;

use LibreScienceTools\LibreScienceToolsConfig;
use LibreScienceTools\Spec\EpubPageList;
use LibreScienceTools\Spec\PandocCommand;
use LibreScienceTools\Spec\SourcePageBreaks;
use LibreScienceTools\Spec\SourceTextFormat;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Converts a Source's convertible text file (HTML, EPUB, JATS XML) to the
 * canonical Markdown companion with the host's `pandoc`.
 *
 * The process is started with an argv array (never a shell string), the
 * binary and timeout come from the extension config (`pandocBinary`,
 * `pandocTimeout`), and the input format is decided by `Spec\PandocCommand`
 * — a format it cannot name with certainty is refused with a clear error
 * rather than guessed at.
 *
 * MediaWiki-bound (FileRepo / Title / config); the argv and format rules are
 * pure and live in `Spec\PandocCommand`.
 *
 * @license GPL-2.0-or-later
 */
final class PandocConverter {

	/** The default pandoc binary. */
	public const DEFAULT_BINARY = '/usr/bin/pandoc';

	/** The default per-file conversion timeout in seconds. */
	public const DEFAULT_TIMEOUT = 120.0;

	/** The timeout of the `pandoc --version` probe in seconds. */
	private const VERSION_TIMEOUT = 10.0;

	/** The longest stderr excerpt quoted in an exception message. */
	private const STDERR_EXCERPT_LENGTH = 400;

	/** @var array<string,string> binary => version token cache */
	private static $versions = [];

	/**
	 * Convert one File page to the canonical Markdown.
	 *
	 * Options (all optional): `mediaDir` — a writable directory in which
	 * pandoc extracts embedded media (`--extract-media`); the caller
	 * (`SourceTextBuilder`) removes it after media enrichment.
	 *
	 * @param array{mediaDir?:string} $options
	 * @return array{markdown:string,converter_version:string,input_format:string}
	 * @throws PandocException when the file is unreadable, its format cannot
	 *   be converted, or pandoc fails / returns no text
	 */
	public static function convert(
		Title $fileTitle,
		LibreScienceToolsConfig $config,
		array $options = []
	): array {
		$path = self::localPath( $fileTitle );
		if ( $path === null ) {
			throw new PandocException(
				'the bytes of ' . $fileTitle->getPrefixedText() . ' are not locally readable'
			);
		}
		$extension = SourceTextFormat::extension( $fileTitle->getText() );
		$head = $extension === 'xml' ? self::readHead( $path ) : '';
		$format = PandocCommand::inputFormatFor( $extension, $head );
		if ( $format === null ) {
			throw new PandocException( self::unsupportedFormatMessage( $fileTitle, $extension ) );
		}
		$binary = $config->pandocBinary();
		$mediaDir = isset( $options['mediaDir'] ) && is_string( $options['mediaDir'] )
			&& trim( $options['mediaDir'] ) !== ''
			? trim( $options['mediaDir'] )
			: null;
		// A JATS/TEI XML article marks page breaks with `<pb>` elements that
		// pandoc drops; inject literal placeholders before the conversion and
		// turn them into canonical page markers afterwards (throwing the
		// throwaway copy away after the run).
		$tempPath = null;
		$inputPath = $path;
		$pageBreaks = false;
		if ( $format === PandocCommand::INPUT_JATS ) {
			$raw = file_get_contents( $path );
			if ( is_string( $raw ) && SourcePageBreaks::hasPageBreaks( $raw ) ) {
				$tempPath = tempnam( wfTempDir(), 'wbpandoc' );
				if ( $tempPath !== false
					&& file_put_contents( $tempPath, SourcePageBreaks::injectPlaceholders( $raw ) ) !== false
				) {
					$inputPath = $tempPath;
					$pageBreaks = true;
				} else {
					wfLogWarning(
						'PandocConverter: could not stage the page-break copy of '
						. $fileTitle->getPrefixedText() . '; converting the original'
					);
					if ( $tempPath !== false ) {
						@unlink( $tempPath );
					}
					$tempPath = null;
				}
			}
		}
		// An EPUB page-list (nav `page-list` or NCX `pageList`) names the
		// fragment where each printed page starts; stage a throwaway copy of
		// the archive with placeholders injected at those anchors.
		if ( $format === PandocCommand::INPUT_EPUB ) {
			$staged = self::stageEpubPageList( $path, $fileTitle );
			if ( $staged !== null ) {
				$tempPath = $staged;
				$inputPath = $staged;
				$pageBreaks = true;
			}
		}
		try {
			$result = self::runProcess(
				PandocCommand::build( $binary, $format, $inputPath, $mediaDir ),
				$config->pandocTimeout()
			);
		} finally {
			if ( $tempPath !== null ) {
				@unlink( $tempPath );
			}
		}
		if ( $result['timedOut'] ) {
			wfLogWarning( sprintf(
				'PandocConverter: %s timed out after %ds',
				$fileTitle->getPrefixedText(),
				(int)$config->pandocTimeout()
			) );
			throw new PandocException( sprintf(
				'pandoc timed out after %d s',
				(int)$config->pandocTimeout()
			) );
		}
		if ( $result['code'] !== 0 ) {
			$excerpt = self::excerpt( $result['stderr'] !== '' ? $result['stderr'] : $result['stdout'] );
			wfLogWarning( sprintf(
				'PandocConverter: pandoc exited %d for %s: %s',
				$result['code'],
				$fileTitle->getPrefixedText(),
				$excerpt
			) );
			throw new PandocException( sprintf(
				'pandoc exited with code %d: %s',
				$result['code'],
				$excerpt !== '' ? $excerpt : 'no error output'
			) );
		}
		$markdown = (string)$result['stdout'];
		if ( $pageBreaks ) {
			$markdown = SourcePageBreaks::replacePlaceholders( $markdown );
		}
		if ( trim( $markdown ) === '' ) {
			wfLogWarning( sprintf(
				'PandocConverter: pandoc returned no text for %s',
				$fileTitle->getPrefixedText()
			) );
			throw new PandocException( 'pandoc returned no text' );
		}
		return [
			'markdown' => $markdown,
			'converter_version' => self::pandocVersion( $binary ),
			'input_format' => $format,
		];
	}

	/**
	 * The pandoc version token (`3.1.3`) of the configured binary, cached;
	 * `''` when the version cannot be read (the conversion itself already
	 * succeeded, so this never fails it).
	 */
	public static function pandocVersion( string $binary ): string {
		if ( isset( self::$versions[$binary] ) ) {
			return self::$versions[$binary];
		}
		$result = self::runProcess(
			PandocCommand::versionCommand( $binary ),
			self::VERSION_TIMEOUT
		);
		$version = $result['code'] === 0
			? PandocCommand::versionFromBanner( $result['stdout'] )
			: '';
		if ( $version === '' ) {
			wfLogWarning( 'PandocConverter: could not read the pandoc version from ' . $binary );
		}
		self::$versions[$binary] = $version;
		return $version;
	}

	/**
	 * If the EPUB carries an EPUB3 nav page-list or an EPUB2 NCX pageList,
	 * return the path of a throwaway copy of the archive with
	 * `WBPAGEBREAK<N>END` placeholders injected into the content documents at
	 * the named anchors; null when the EPUB has no page-list (or cannot be
	 * staged — the original is then converted unchanged).
	 */
	private static function stageEpubPageList( string $path, Title $fileTitle ): ?string {
		if ( !class_exists( \ZipArchive::class ) ) {
			wfLogWarning( 'PandocConverter: PHP zip extension is unavailable; EPUB page-list ignored' );
			return null;
		}
		$zip = new \ZipArchive();
		if ( $zip->open( $path ) !== true ) {
			wfLogWarning(
				'PandocConverter: could not open EPUB ' . $fileTitle->getPrefixedText() . ' as a zip'
			);
			return null;
		}
		$tempPath = null;
		try {
			$container = $zip->getFromName( 'META-INF/container.xml' );
			if ( !is_string( $container ) ) {
				return null;
			}
			$opfPath = EpubPageList::containerRootfile( $container );
			if ( $opfPath === null ) {
				return null;
			}
			$opf = $zip->getFromName( $opfPath );
			if ( !is_string( $opf ) ) {
				return null;
			}
			$refs = EpubPageList::parseOpf( $opf );
			$pages = [];
			if ( $refs['nav'] !== null ) {
				[ $navPath ] = EpubPageList::resolveHref( $opfPath, $refs['nav'] );
				$nav = $zip->getFromName( $navPath );
				if ( is_string( $nav ) ) {
					$pages = EpubPageList::parseNav( $nav, $navPath );
				}
			}
			if ( $pages === [] && $refs['ncx'] !== null ) {
				[ $ncxPath ] = EpubPageList::resolveHref( $opfPath, $refs['ncx'] );
				$ncx = $zip->getFromName( $ncxPath );
				if ( is_string( $ncx ) ) {
					$pages = EpubPageList::parseNcx( $ncx, $ncxPath );
				}
			}
			if ( $pages === [] ) {
				return null;
			}
			$tempPath = tempnam( wfTempDir(), 'wbepub' );
			if ( $tempPath === false ) {
				return null;
			}
			$out = new \ZipArchive();
			if ( $out->open( $tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) !== true ) {
				@unlink( $tempPath );
				return null;
			}
			for ( $index = 0; $index < $zip->numFiles; $index++ ) {
				$name = $zip->getNameIndex( $index );
				if ( $name === false || str_ends_with( $name, '/' ) ) {
					continue;
				}
				$bytes = $zip->getFromIndex( $index );
				if ( !is_string( $bytes ) ) {
					continue;
				}
				$normalized = EpubPageList::normalizePath( $name );
				if ( isset( $pages[$normalized] ) ) {
					$bytes = EpubPageList::injectPlaceholders( $bytes, $pages[$normalized] );
				}
				$out->addFromString( $name, $bytes );
				if ( strtolower( $name ) === 'mimetype' ) {
					$out->setCompressionName( $name, \ZipArchive::CM_STORE );
				}
			}
			$out->close();
			return $tempPath;
		} catch ( \Throwable $e ) {
			wfLogWarning(
				'PandocConverter: EPUB page-list staging failed for '
				. $fileTitle->getPrefixedText() . ': ' . $e->getMessage()
			);
			if ( $tempPath !== null ) {
				@unlink( $tempPath );
			}
			return null;
		} finally {
			$zip->close();
		}
	}

	/** The local filesystem path of a File page, or null when unreadable. */
	private static function localPath( Title $fileTitle ): ?string {
		if ( $fileTitle->getNamespace() !== NS_FILE ) {
			return null;
		}
		$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile( $fileTitle );
		if ( $file === false || !$file->exists() ) {
			return null;
		}
		$path = $file->getLocalRefPath();
		if ( $path === false || !is_file( $path ) || !is_readable( $path ) ) {
			return null;
		}
		return $path;
	}

	/** The first bytes of a file, for the XML root sniff. */
	private static function readHead( string $path ): string {
		$handle = @fopen( $path, 'rb' );
		if ( $handle === false ) {
			return '';
		}
		try {
			$head = fread( $handle, PandocCommand::XML_SNIFF_BYTES );
			return is_string( $head ) ? $head : '';
		} finally {
			fclose( $handle );
		}
	}

	/** The clear refusal for a format that is not converted. */
	private static function unsupportedFormatMessage( Title $fileTitle, string $extension ): string {
		$name = $fileTitle->getPrefixedText();
		if ( $extension === 'xml' ) {
			return "{$name}: the XML root element is not JATS (<article>); "
				. 'PreTeXt and other XML dialects are not converted';
		}
		if ( $extension === '' ) {
			return "{$name} has no file extension, so no conversion format is known";
		}
		return "{$name}: no pandoc conversion is defined for .{$extension}";
	}

	/** One whitespace-collapsed, length-capped line of process output. */
	private static function excerpt( string $text ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? $text );
		if ( strlen( $text ) > self::STDERR_EXCERPT_LENGTH ) {
			$text = substr( $text, 0, self::STDERR_EXCERPT_LENGTH ) . '…';
		}
		return $text;
	}

	/**
	 * Default process runner: proc_open with an argument array (no shell
	 * interpolation), stdout/stderr drained concurrently and the process
	 * killed when the timeout expires.
	 *
	 * @param list<string> $command
	 * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
	 */
	public static function runProcess( array $command, float $timeout ): array {
		$descriptors = [
			0 => [ 'pipe', 'r' ],
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		];
		$process = @proc_open( $command, $descriptors, $pipes );
		if ( !is_resource( $process ) ) {
			return [
				'code' => 127,
				'stdout' => '',
				'stderr' => 'process could not start (proc_open failed)',
				'timedOut' => false,
			];
		}
		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$stdout = '';
		$stderr = '';
		$timedOut = false;
		$deadline = microtime( true ) + max( 1.0, $timeout );
		while ( true ) {
			$read = [];
			if ( !feof( $pipes[1] ) ) {
				$read[] = $pipes[1];
			}
			if ( !feof( $pipes[2] ) ) {
				$read[] = $pipes[2];
			}
			if ( $read === [] ) {
				break;
			}
			$remaining = $deadline - microtime( true );
			if ( $remaining <= 0 ) {
				$timedOut = true;
				break;
			}
			$write = null;
			$except = null;
			$micros = (int)min( 1000000, max( 1000, (int)round( $remaining * 1000000 ) ) );
			$ready = @stream_select( $read, $write, $except, 0, $micros );
			if ( $ready === false ) {
				break;
			}
			if ( $ready === 0 ) {
				continue;
			}
			foreach ( $read as $stream ) {
				$chunk = fread( $stream, 65536 );
				if ( !is_string( $chunk ) || $chunk === '' ) {
					continue;
				}
				if ( $stream === $pipes[1] ) {
					$stdout .= $chunk;
				} else {
					$stderr .= $chunk;
				}
			}
		}
		if ( $timedOut ) {
			@proc_terminate( $process, 9 );
		}
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		return [
			'code' => $code,
			'stdout' => $stdout,
			'stderr' => $stderr,
			'timedOut' => $timedOut,
		];
	}
}
