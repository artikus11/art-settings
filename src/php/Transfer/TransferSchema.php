<?php

namespace Art\Settings\Transfer;

use JsonException;
use RuntimeException;

/**
 * Конверт файла переноса настроек и проверки его структуры.
 *
 * Формат:
 * {
 *   "schema": "art-settings-transfer",
 *   "version": 1,
 *   "option_key": "sklw_settings",
 *   "plugin": "skl-wallet",
 *   "plugin_version": "1.1.0",
 *   "exported_at": "2026-12-18T10:00:00+00:00",
 *   "fields": { "<field_id>": <value> }
 * }
 *
 * Сообщения об ошибках не содержат сырой JSON и значений полей — только
 * идентификаторы (option_key/plugin) и коды причин.
 */
final class TransferSchema {

	public const SCHEMA = 'art-settings-transfer';

	public const VERSION = 1;

	/**
	 * Лимит размера файла импорта: 1 МБ.
	 */
	public const MAX_FILE_SIZE = 1048576;

	/**
	 * Срок жизни предпросмотра в transient-кэше: 30 минут.
	 */
	public const PREVIEW_TTL = 1800;

	public const BACKUP_SUFFIX = '_ast_transfer_backup';


	/**
	 * Собирает конверт с метаданными формата.
	 *
	 * @param string $option_key     Ключ опции плагина.
	 * @param string $plugin         Слаг плагина.
	 * @param string $plugin_version Версия плагина.
	 * @param array  $fields         Поля id → значение.
	 *
	 * @return array
	 */
	public static function build_envelope( string $option_key, string $plugin, string $plugin_version, array $fields ): array {

		return [
			'schema'         => self::SCHEMA,
			'version'        => self::VERSION,
			'option_key'     => $option_key,
			'plugin'         => $plugin,
			'plugin_version' => $plugin_version,
			'exported_at'    => gmdate( 'c' ),
			'fields'         => $fields,
		];
	}


	/**
	 * @param array<string, mixed> $envelope
	 *
	 * @throws RuntimeException Если JSON не сериализовался.
	 */
	public static function encode( array $envelope ): string {

		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

		if ( function_exists( 'wp_json_encode' ) ) {
			$json = wp_json_encode( $envelope, $flags );
		} else {
			$json = json_encode( $envelope, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		}

		if ( ! is_string( $json ) ) {

			throw new RuntimeException( 'Не удалось сериализовать конверт настроек в JSON.' );
		}

		return $json;
	}


	/**
	 * Разбор и проверка конверта.
	 *
	 * @return array{ok:bool, error_code:string, errors:list<string>, envelope:array<string, mixed>|null}
	 */
	public static function decode( string $json, ?TransferLogger $logger = null ): array {

		$fail = static function ( string $error_code, string $message, array $context = [] ) use ( $logger ): array {

			if ( $logger ) {

				$level = 'empty' === $error_code ? 'warning' : 'error';
				$logger->$level( 'decode: ' . $message, array_merge( [ 'error_code' => $error_code ], $context ) );
			}

			return [
				'ok'         => false,
				'error_code' => $error_code,
				'errors'     => [ $message ],
				'envelope'   => null,
			];
		};

		if ( '' === trim( $json ) ) {

			return $fail( 'empty', 'Файл настроек пуст.' );
		}

		if ( strlen( $json ) > self::MAX_FILE_SIZE ) {

			return $fail( 'too_large', 'Файл настроек превышает лимит 1 МБ.' );
		}

		try {

			$decoded = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {

			return $fail( 'invalid_json', 'Файл настроек не является корректным JSON.' );
		}

		if ( ! is_array( $decoded ) || ( [] !== $decoded && self::is_list( $decoded ) ) ) {

			return $fail( 'structure', 'Файл настроек должен быть JSON-объектом.' );
		}

		$declared_option = is_string( $decoded['option_key'] ?? null ) ? $decoded['option_key'] : '';
		$declared_plugin = is_string( $decoded['plugin'] ?? null ) ? $decoded['plugin'] : '';

		if ( ( $decoded['schema'] ?? null ) !== self::SCHEMA ) {

			return $fail( 'schema', 'Неподдерживаемая схема файла настроек.', [
				'option_key' => $declared_option,
				'plugin'     => $declared_plugin,
			] );
		}

		$version = $decoded['version'] ?? null;
		if ( ! is_int( $version ) || self::VERSION !== $version ) {

			return $fail( 'version', 'Неподдерживаемая версия формата файла настроек.', [
				'option_key' => $declared_option,
				'plugin'     => $declared_plugin,
			] );
		}

		foreach ( [ 'option_key', 'plugin', 'exported_at' ] as $key ) {
			if ( ! is_string( $decoded[ $key ] ?? null ) || '' === trim( $decoded[ $key ] ) ) {

				return $fail( 'structure', sprintf( 'В файле настроек отсутствует или пустое поле «%s».', $key ), [
					'option_key' => $declared_option,
					'plugin'     => $declared_plugin,
				] );
			}
		}

		if ( ! array_key_exists( 'plugin_version', $decoded ) || ! is_string( $decoded['plugin_version'] ) ) {

			return $fail( 'structure', 'В файле настроек отсутствует или некорректно поле «plugin_version».', [
				'option_key' => $declared_option,
				'plugin'     => $declared_plugin,
			] );
		}

		$fields = $decoded['fields'] ?? null;
		if ( ! is_array( $fields ) || ( [] !== $fields && self::is_list( $fields ) ) ) {

			return $fail( 'structure', 'Поле «fields» должно быть объектом «id поля → значение».', [
				'option_key' => $declared_option,
				'plugin'     => $declared_plugin,
			] );
		}

		$envelope = [
			'schema'         => self::SCHEMA,
			'version'        => self::VERSION,
			'option_key'     => $decoded['option_key'],
			'plugin'         => $decoded['plugin'],
			'plugin_version' => $decoded['plugin_version'],
			'exported_at'    => $decoded['exported_at'],
			'fields'         => $fields,
		];

		if ( $logger ) {

			$logger->debug( 'decode: конверт разобран', [
				'schema'     => self::SCHEMA,
				'version'    => self::VERSION,
				'option_key' => $envelope['option_key'],
				'plugin'     => $envelope['plugin'],
				'fields'     => count( $fields ),
			] );
		}

		return [
			'ok'         => true,
			'error_code' => '',
			'errors'     => [],
			'envelope'   => $envelope,
		];
	}


	/**
	 * Проверка, что конверт предназначен именно этому плагину/опции.
	 *
	 * @param array<string, mixed> $envelope
	 *
	 * @return array{ok:bool, error_code:string, errors:list<string>}
	 */
	public static function validate_target( array $envelope, string $option_key, string $plugin, ?TransferLogger $logger = null ): array {

		$errors = [];

		$file_option = (string) ( $envelope['option_key'] ?? '' );
		$file_plugin = (string) ( $envelope['plugin'] ?? '' );

		if ( $file_option !== $option_key ) {

			$errors[] = sprintf(
				'Файл настроек относится к другой опции («%s»), ожидалась «%s».',
				$file_option,
				$option_key
			);
		}

		if ( $file_plugin !== $plugin ) {

			$errors[] = sprintf(
				'Файл настроек относится к другому плагину («%s»), ожидался «%s».',
				$file_plugin,
				$plugin
			);
		}

		if ( [] !== $errors ) {

			if ( $logger ) {

				$logger->warning( 'validate_target: файл предназначен другому получателю', [
					'option_key'      => $option_key,
					'plugin'          => $plugin,
					'file_option_key' => $file_option,
					'file_plugin'     => $file_plugin,
				] );
			}

			return [
				'ok'         => false,
				'error_code' => 'target',
				'errors'     => $errors,
			];
		}

		return [
			'ok'         => true,
			'error_code' => '',
			'errors'     => [],
		];
	}


	public static function backup_option_key( string $option_key ): string {

		return $option_key . self::BACKUP_SUFFIX;
	}


	/**
	 * Совместимый с PHP < 8.1 аналог array_is_list().
	 *
	 * @param array<mixed> $value
	 */
	public static function is_list( array $value ): bool {

		if ( function_exists( 'array_is_list' ) ) {

			return array_is_list( $value );
		}

		if ( [] === $value ) {

			return true;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
