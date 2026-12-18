<?php

namespace Art\Settings\Transfer;

/**
 * Логгер механизма Transfer с префиксом [art-settings][transfer].
 *
 * Debug/info/warning пишутся только при WP_DEBUG (и с учётом фильтра
 * art_settings_transfer_log_enabled, default — значение WP_DEBUG); error —
 * всегда, пока фильтр не выключил явно. Значения полей, секреты и сырой
 * JSON в лог не передаются: контекст — только скаляры/счётчики/имена полей.
 */
final class TransferLogger {

	public const PREFIX = '[art-settings][transfer]';

	public const FILTER_ENABLED = 'art_settings_transfer_log_enabled';

	/**
	 * @var callable(string): void
	 */
	protected $writer;

	/**
	 * Решатель включения записи: (bool $enabled, string $level, string $message) → bool.
	 *
	 * @var callable(bool, string, string): bool
	 */
	protected $filter;


	/**
	 * @param callable(string): void|null                $writer Точка записи (для тестов); default — error_log().
	 * @param callable(bool, string, string): bool|null  $filter Решатель включения (для тестов); default — WP_DEBUG + фильтр.
	 */
	public function __construct( ?callable $writer = null, ?callable $filter = null ) {

		$this->writer = $writer ?? static function ( string $line ): void {

			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		};

		$this->filter = $filter ?? static function ( bool $enabled, string $level, string $message ): bool {

			if ( function_exists( 'apply_filters' ) ) {

				return (bool) apply_filters( self::FILTER_ENABLED, $enabled, $level, $message );
			}

			return $enabled;
		};
	}


	/**
	 * Пишет отладочное сообщение (только при WP_DEBUG / разрешающем фильтре).
	 *
	 * @param string $message Сообщение.
	 * @param array  $context Контекст: только скаляры/имена полей.
	 */
	public function debug( string $message, array $context = [] ): void {

		$this->write( 'debug', $message, $context, false );
	}


	/**
	 * Пишет информационное сообщение (только при WP_DEBUG / разрешающем фильтре).
	 *
	 * @param string $message Сообщение.
	 * @param array  $context Контекст: только скаляры/имена полей.
	 */
	public function info( string $message, array $context = [] ): void {

		$this->write( 'info', $message, $context, false );
	}


	/**
	 * Пишет предупреждение (только при WP_DEBUG / разрешающем фильтре).
	 *
	 * @param string $message Сообщение.
	 * @param array  $context Контекст: только скаляры/имена полей.
	 */
	public function warning( string $message, array $context = [] ): void {

		$this->write( 'warning', $message, $context, false );
	}


	/**
	 * Пишет ошибку (всегда, если фильтр не выключил явно).
	 *
	 * @param string $message Сообщение.
	 * @param array  $context Контекст: только скаляры/имена полей.
	 */
	public function error( string $message, array $context = [] ): void {

		$this->write( 'error', $message, $context, true );
	}


	/**
	 * Имена полей (только ключи) из массива id → значение/Field.
	 *
	 * @param array $fields Массив id → значение/Field.
	 *
	 * @return list<string>
	 */
	public static function field_names( array $fields ): array {

		$names = [];

		foreach ( array_keys( $fields ) as $key ) {

			$names[] = (string) $key;
		}

		return $names;
	}


	/**
	 * Запись строки лога в writer после проверки включения.
	 *
	 * @param string $level   Уровень: debug|info|warning|error.
	 * @param string $message Сообщение.
	 * @param array  $context Контекст.
	 * @param bool   $always  Писать всегда (для error).
	 */
	protected function write( string $level, string $message, array $context, bool $always ): void {

		$enabled = $always ? true : ( defined( 'WP_DEBUG' ) && WP_DEBUG );
		$enabled = ( $this->filter )( $enabled, $level, $message );

		if ( ! $enabled ) {

			return;
		}

		$line = self::PREFIX . ' ' . $message;

		if ( [] !== $context ) {

			$payload = self::sanitize_context( $context );

			if ( function_exists( 'wp_json_encode' ) ) {
				$json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			} else {
				$json = json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}

			if ( is_string( $json ) ) {

				$line .= ' ' . $json;
			}
		}

		( $this->writer )( $line );
	}


	/**
	 * Пропускает в лог только скаляры/null и списки скаляров; объекты и
	 * вложенные ассоциативные значения отбрасываются (риск утечки значений
	 * полей/секретов). Длинные строки обрезаются.
	 *
	 * @param array $context Контекст сообщения.
	 *
	 * @return array
	 */
	protected static function sanitize_context( array $context ): array {

		$clean = [];

		foreach ( $context as $key => $value ) {

			if ( is_string( $value ) ) {

				$clean[ $key ] = self::truncate( $value );

				continue;
			}

			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {

				$clean[ $key ] = $value;

				continue;
			}

			if ( is_array( $value ) && TransferSchema::is_list( $value ) ) {

				$list = [];

				foreach ( $value as $item ) {

					if ( is_string( $item ) ) {

						$list[] = self::truncate( $item );

						continue;
					}

					if ( is_int( $item ) || is_float( $item ) || is_bool( $item ) || null === $item ) {

						$list[] = $item;
					}
				}

				$clean[ $key ] = $list;
			}
		}

		return $clean;
	}


	protected static function truncate( string $value ): string {

		if ( function_exists( 'mb_substr' ) ) {

			return mb_substr( $value, 0, 200 );
		}

		return substr( $value, 0, 200 );
	}
}
