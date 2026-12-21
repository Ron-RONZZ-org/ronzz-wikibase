<?php

declare( strict_types = 1 );

/**
 * Pure-PHP stubs of the MediaWiki RDBMS/config contracts PageFinder uses.
 *
 * The unit-test image has no MediaWiki runtime. These minimal stand-ins let
 * PageFinderTest build the ignore-case query and observe the generated WHERE
 * conditions. FakeDatabase deliberately has no escapeLike() method: the
 * regression was a call to that non-existent Database method.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Config;

interface Config {
	/**
	 * @param string $name
	 * @return mixed
	 */
	public function get( $name );

	/**
	 * @param string $name
	 * @return bool
	 */
	public function has( $name );
}

namespace Wikimedia\Rdbms;

interface IConnectionProvider {
	/** @return object */
	public function getReplicaDatabase();
}

namespace Tests\Unit\FindReplace;

use MediaWiki\Config\Config;
use Wikimedia\Rdbms\IConnectionProvider;

final class FakeConfig implements Config {
	public function get( $name ) {
		return null;
	}

	public function has( $name ) {
		return false;
	}
}

final class FakeSelectQueryBuilder {
	/** @var list<mixed> */
	public array $whereCalls = [];

	/**
	 * @param list<object> $rows
	 */
	public function __construct( private array $rows = [] ) {
	}

	public function select( $fields ): self {
		return $this;
	}

	public function from( $table ): self {
		return $this;
	}

	public function join( $table, $alias = null, $condition = null ): self {
		return $this;
	}

	public function where( $conditions ): self {
		$this->whereCalls[] = $conditions;
		return $this;
	}

	public function orderBy( $fields ): self {
		return $this;
	}

	public function limit( $limit ): self {
		return $this;
	}

	public function caller( $fname ): self {
		return $this;
	}

	/** @return list<object> */
	public function fetchResultSet(): array {
		return $this->rows;
	}
}

final class FakeDatabase {
	public FakeSelectQueryBuilder $query;

	/**
	 * @param list<object> $rows
	 */
	public function __construct( array $rows = [] ) {
		$this->query = new FakeSelectQueryBuilder( $rows );
	}

	public function newSelectQueryBuilder(): FakeSelectQueryBuilder {
		return $this->query;
	}

	public function buildIntegerCast( $field ): string {
		return "CAST($field AS UNSIGNED)";
	}

	public function addQuotes( $value ): string {
		return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string)$value ) . "'";
	}
}

final class FakeConnectionProvider implements IConnectionProvider {
	public function __construct( private readonly FakeDatabase $plugin ) {
	}

	public function getReplicaDatabase(): FakeDatabase {
		return $this->plugin;
	}
}
