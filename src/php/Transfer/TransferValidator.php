<?php

namespace Art\Settings\Transfer;

use Art\Settings\Fields\Checkbox;
use Art\Settings\Fields\ColorPicker;
use Art\Settings\Fields\Field;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Radio;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Textarea;
use Art\Settings\Fields\Toggle;

/**
 * Валидация полей конверта Transfer до Field::sanitize().
 *
 * Политика строгости:
 * - неизвестные/sensitive/excluded ключи файла пропускаются с предупреждением
 *   (значения этих ключей не читаются и не санитайзятся);
 * - невалидное значение зарегистрированного переносимого поля (тип/опции/формат)
 *   блокирует импорт целиком: ok=false, fields=[], ошибки — без значений полей;
 * - только после успешной валидации значения проходят через Field::sanitize().
 */
final class TransferValidator {

	private ?TransferLogger $logger;


	public function __construct( ?TransferLogger $logger = null ) {

		$this->logger = $logger;
	}


	/**
	 * @param array<string, mixed> $envelope
	 *
	 * @return array{
	 *     ok: bool,
	 *     error_code: string,
	 *     errors: list<string>,
	 *     warnings: list<string>,
	 *     fields: array<string, mixed>,
	 *     ignored: array<string, string>
	 * }
	 */
	public function validate_envelope(
		array $envelope,
		string $option_key,
		string $plugin,
		TransferFieldCatalog $catalog
	): array {

		$target = TransferSchema::validate_target( $envelope, $option_key, $plugin, $this->logger );

		if ( ! $target['ok'] ) {

			return [
				'ok'         => false,
				'error_code' => $target['error_code'],
				'errors'     => $target['errors'],
				'warnings'   => [],
				'fields'     => [],
				'ignored'    => [],
			];
		}

		$raw_fields = is_array( $envelope['fields'] ?? null ) ? $envelope['fields'] : [];

		$errors   = [];
		$warnings = [];
		$ignored  = [];
		$accepted = [];
		$error_ids = [];

		foreach ( $raw_fields as $field_id => $value ) {

			$id = (string) $field_id;

			if ( ! $catalog->is_registered( $id ) ) {

				$ignored[ $id ] = 'unknown';
				$warnings[]     = sprintf( 'Неизвестное поле «%s» пропущено.', $id );
				$this->logger?->warning( 'validate_envelope: неизвестное поле пропущено', [
					'option_key' => $option_key,
					'field'      => $id,
					'reason'     => 'unknown',
				] );

				continue;
			}

			if ( ! $catalog->is_transferable( $id ) ) {

				$reason         = $catalog->ignore_reason( $id ) ?? 'excluded';
				$ignored[ $id ] = $reason;

				if ( 'sensitive' === $reason ) {
					$warnings[] = sprintf( 'Sensitive-поле «%s» пропущено.', $id );
				} else {
					$warnings[] = sprintf( 'Поле «%s» исключено конфигурацией и пропущено.', $id );
				}

				$this->logger?->warning( 'validate_envelope: поле пропущено', [
					'option_key' => $option_key,
					'field'      => $id,
					'reason'     => $reason,
				] );

				continue;
			}

			$field = $catalog->get( $id );

			if ( null === $field ) {

				continue;
			}

			$field_errors = $this->validate_value_errors( $field, $value, $id, $warnings );

			if ( [] !== $field_errors ) {

				$errors    = array_merge( $errors, $field_errors );
				$error_ids[] = $id;

				continue;
			}

			$accepted[ $id ] = $value;
		}

		if ( [] !== $errors ) {

			$this->logger?->error( 'validate_envelope: импорт заблокирован — невалидные значения полей', [
				'option_key'     => $option_key,
				'plugin'         => $plugin,
				'error_fields'   => $error_ids,
				'errors_count'   => count( $errors ),
				'warnings_count' => count( $warnings ),
			] );

			return [
				'ok'         => false,
				'error_code' => 'invalid_values',
				'errors'     => $errors,
				'warnings'   => $warnings,
				'fields'     => [],
				'ignored'    => $ignored,
			];
		}

		$sanitized = [];

		foreach ( $accepted as $id => $value ) {

			$field = $catalog->get( $id );

			if ( null !== $field ) {

				$sanitized[ $id ] = $field->sanitize( $value );
			}
		}

		$this->logger?->debug( 'validate_envelope: валидация конверта завершена', [
			'option_key'     => $option_key,
			'plugin'         => $plugin,
			'fields_in_file' => count( $raw_fields ),
			'transferable'   => count( $sanitized ),
			'warnings_count' => count( $warnings ),
			'ignored'        => array_keys( $ignored ),
		] );

		return [
			'ok'         => true,
			'error_code' => '',
			'errors'     => [],
			'warnings'   => $warnings,
			'fields'     => $sanitized,
			'ignored'    => $ignored,
		];
	}


	/**
	 * Валидация одного значения поля (без санитайза).
	 *
	 * @param Field  $field    Поле.
	 * @param mixed  $value    Значение.
	 * @param string $path     Путь для сообщений.
	 * @param array  $warnings Сбор предупреждений.
	 */
	public function validate_value( Field $field, mixed $value, string $path = '', array &$warnings = [] ): ?string {

		$errors = $this->validate_value_errors( $field, $value, $path, $warnings );

		return $errors[0] ?? null;
	}


	/**
	 * Все ошибки значения поля (рекурсивно для Repeater).
	 *
	 * @param Field  $field    Поле.
	 * @param mixed  $value    Значение.
	 * @param string $path     Путь для сообщений.
	 * @param array  $warnings Сбор предупреждений.
	 *
	 * @return list<string>
	 */
	public function validate_value_errors( Field $field, mixed $value, string $path = '', array &$warnings = [] ): array {

		if ( '' === $path ) {

			$path = (string) $field->get_id();
		}

		$error = static fn( string $suffix ): array => [ sprintf( 'Поле «%s»: %s', $path, $suffix ) ];

		if ( $field instanceof Repeater ) {

			return $this->validate_repeater_errors( $field, $value, $path, $warnings );
		}

		if ( $field instanceof Select || $field instanceof Radio ) {

			$options = $field->get_options();

			if ( ! is_scalar( $value ) || is_bool( $value ) ) {

				return $error( 'ожидается значение из списка допустимых.' );
			}

			$key = (string) $value;

			if ( ! array_key_exists( $key, $options ) && ! ( is_int( $value ) && array_key_exists( $value, $options ) ) ) {

				return $error( 'недопустимое значение select/radio.' );
			}

			return [];
		}

		if ( $field instanceof Number ) {

			if ( ! is_numeric( $value ) || is_bool( $value ) ) {

				return $error( 'ожидается число.' );
			}

			if ( ! is_finite( (float) $value ) ) {

				return $error( 'число должно быть конечным.' );
			}

			return [];
		}

		if ( $field instanceof Toggle || $field instanceof Checkbox ) {

			if ( is_bool( $value ) ) {

				return [];
			}

			if ( 0 === $value || 1 === $value || '0' === $value || '1' === $value ) {

				return [];
			}

			if ( is_string( $value ) ) {

				$normalized = strtolower( trim( $value ) );

				if ( in_array( $normalized, [ 'true', 'false' ], true ) ) {

					return [];
				}
			}

			return $error( 'ожидается boolean-значение (true/false/0/1).' );
		}

		if ( $field instanceof ColorPicker ) {

			if ( ! is_string( $value ) || null === sanitize_hex_color( $value ) ) {

				return $error( 'ожидается hex-цвет (#rrggbb).' );
			}

			return [];
		}

		if ( $field instanceof Text || $field instanceof Textarea ) {

			if ( ! is_scalar( $value ) || is_bool( $value ) ) {

				return $error( 'ожидается строка.' );
			}

			return [];
		}

		// Прочие наследники Field: базовая проверка, финальные инварианты — sanitize().
		if ( ! is_scalar( $value ) && ! is_array( $value ) ) {

			return $error( 'недопустимый тип значения.' );
		}

		return [];
	}


	/**
	 * Все ошибки значения Repeater (строки и вложенные подполя).
	 *
	 * @param Repeater $repeater Поле-репитер.
	 * @param mixed    $value    Значение.
	 * @param string   $path     Путь для сообщений.
	 * @param array    $warnings Сбор предупреждений.
	 *
	 * @return list<string>
	 */
	protected function validate_repeater_errors( Repeater $repeater, mixed $value, string $path, array &$warnings ): array {

		if ( ! is_array( $value ) || ! TransferSchema::is_list( $value ) ) {

			return [ sprintf( 'Поле «%s»: ожидается список строк.', $path ) ];
		}

		$sub_fields = $repeater->get_fields();
		$errors     = [];
		$row_number = 0;

		foreach ( $value as $row ) {

			$row_path = sprintf( '%s[%d]', $path, $row_number );

			if ( ! is_array( $row ) ) {

				$errors[] = sprintf( 'Поле «%s»: строка должна быть объектом.', $row_path );

				++$row_number;

				continue;
			}

			foreach ( $row as $sub_key => $sub_value ) {

				$sub_id = (string) $sub_key;

				if ( ! array_key_exists( $sub_id, $sub_fields ) ) {

					$warnings[] = sprintf( 'Поле «%s»: неизвестное подполе «%s» пропущено.', $path, $sub_id );

					continue;
				}

				$sub_field = $sub_fields[ $sub_id ];

				if ( ! is_object( $sub_field ) || ! $sub_field instanceof Field ) {

					continue;
				}

				$sub_errors = $this->validate_value_errors( $sub_field, $sub_value, $row_path . '.' . $sub_id, $warnings );

				if ( [] !== $sub_errors ) {

					$errors = array_merge( $errors, $sub_errors );
				}
			}

			++$row_number;
		}

		$max_rows = $repeater->get_max_rows();

		if ( null !== $max_rows && count( $value ) > $max_rows ) {

			$warnings[] = sprintf(
				'Поле «%s»: строк %d больше допустимого максимума %d — лишние будут обрезаны.',
				$path,
				count( $value ),
				$max_rows
			);
		}

		return $errors;
	}
}
