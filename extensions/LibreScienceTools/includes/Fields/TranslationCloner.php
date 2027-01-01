<?php

declare( strict_types = 1 );

namespace LibreScienceTools\Fields;

/**
 * The language-text HTMLForm cloner field — one builder shared by
 * Special:AddQuotation (content items), Special:AddSource/law (legal
 * provisions: language + translated text) and the AddSource abstract
 * (language + abstract text): a language combobox + a textarea per row,
 * submitted as `wp<field>[i][language|<textKey>]`. The delete control's
 * confirmation dialog is wired by `resources/translations.js` (loaded by the
 * consuming page).
 *
 * @license GPL-2.0-or-later
 */
final class TranslationCloner {

	/**
	 * @param array<string,string> $languageOptions code => display name
	 * @param array<string,string> $messages label message keys: add, delete,
	 *   language, text (defaults: the "Add translation" messages)
	 * @param string $textField the submitted text subfield key (`content` for
	 *   the added-translation rows, `text` for the abstract rows)
	 * @param array<string,array<string,mixed>> $extraFields optional extra
	 *   subfields appended after the text subfield (the abstract row's
	 *   provenance kind + detail)
	 * @return array<string,mixed> the cloner field descriptor
	 */
	public static function spec(
		array $languageOptions,
		array $messages = [],
		string $textField = 'content',
		array $extraFields = []
	): array {
		$messages += [
			'add' => 'libresciencetools-add-translation-add',
			'delete' => 'libresciencetools-add-translation-delete',
			'language' => 'libresciencetools-add-translation-language',
			'text' => 'libresciencetools-add-translation-text',
		];
		return [
			'type' => 'cloner',
			'create-button-message' => $messages['add'],
			'delete-button-message' => $messages['delete'],
			'fields' => [
				'language' => [
					'type' => 'combobox',
					'label-message' => $messages['language'],
					'options' => $languageOptions,
				],
				$textField => [
					'type' => 'textarea',
					'label-message' => $messages['text'],
					'rows' => 3,
				],
			] + $extraFields,
		];
	}
}
