<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Api;

/**
 * api.php?action=authorresolve — legacy alias of action=personresolve
 * (the read-only person-name resolution is field-agnostic; authors and
 * editors resolve the same way). Kept so existing prompts and callers keep
 * working; returns the same result under the old `authorresolve` key.
 *
 * @license GPL-2.0-or-later
 */
class ApiAuthorResolve extends ApiPersonResolve {

	protected function resultKey(): string {
		return 'authorresolve';
	}
}
