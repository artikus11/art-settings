<?php

namespace Art\Settings\Transfer;

/**
 * Хранилище кандидатов предпросмотра импорта в transient-кэше.
 *
 * Кандидат привязан к пользователю, option_key и режиму импорта; id —
 * случайная hex-строка (16 байт). TTL — TransferSchema::PREVIEW_TTL (30 мин).
 * Значения полей кандидата в лог не пишутся.
 */
final class TransferPreviewStore {

	public const PREFIX = 'ast_transfer_preview_';

	private ?TransferLogger $logger;


	public function __construct( ?TransferLogger $logger = null ) {

		$this->logger = $logger;
	}


	/**
	 * Генерирует id предпросмотра (32 hex-символа).
	 */
	public static function generate_id(): string {

		return bin2hex( random_bytes( 16 ) );
	}


	public static function transient_key( string $preview_id ): string {

		return self::PREFIX . $preview_id;
	}


	public static function is_valid_id( string $preview_id ): bool {

		return 1 === preg_match( '/^[a-f0-9]{32}$/', $preview_id );
	}


	/**
	 * Сохраняет кандидата предпросмотра и возвращает его id.
	 *
	 * @param int    $user_id    ID пользователя.
	 * @param string $option_key Ключ опции плагина.
	 * @param string $plugin     Слаг плагина.
	 * @param string $mode       Режим merge|replace.
	 * @param array  $candidate  Санитайзнутые значения полей id → значение.
	 * @param array  $warnings   Предупреждения валидатора.
	 */
	public function save(
		int $user_id,
		string $option_key,
		string $plugin,
		string $mode,
		array $candidate,
		array $warnings = []
	): string {

		$preview_id = self::generate_id();
		$payload    = [
			'user_id'    => $user_id,
			'option_key' => $option_key,
			'plugin'     => $plugin,
			'mode'       => $mode,
			'candidate'  => $candidate,
			'warnings'   => array_values( array_map( 'strval', $warnings ) ),
			'created_at' => time(),
		];

		$saved = set_transient( self::transient_key( $preview_id ), $payload, TransferSchema::PREVIEW_TTL );

		if ( false === $saved ) {

			$this->logger?->error( 'preview_store: не удалось сохранить предпросмотр в transient', [
				'preview_id'   => $preview_id,
				'option_key'   => $option_key,
				'plugin'       => $plugin,
				'fields_count' => count( $candidate ),
			] );
		}

		$this->logger?->debug( 'preview_store: предпросмотр сохранён', [
			'preview_id'   => $preview_id,
			'option_key'   => $option_key,
			'plugin'       => $plugin,
			'mode'         => $mode,
			'fields_count' => count( $candidate ),
			'ttl'          => TransferSchema::PREVIEW_TTL,
		] );

		return $preview_id;
	}


	/**
	 * Возвращает payload предпросмотра или null, если он отсутствует/истёк
	 * или не принадлежит пользователю/опции.
	 *
	 * @return array|null
	 */
	public function get( string $preview_id, int $user_id, string $option_key ): ?array {

		if ( ! self::is_valid_id( $preview_id ) ) {

			$this->logger?->warning( 'preview_store: некорректный id предпросмотра', [
				'option_key' => $option_key,
				'reason'     => 'invalid_id',
			] );

			return null;
		}

		$payload = get_transient( self::transient_key( $preview_id ) );

		if ( ! is_array( $payload ) ) {

			$this->logger?->warning( 'preview_store: предпросмотр не найден или истёк', [
				'preview_id' => $preview_id,
				'option_key' => $option_key,
				'reason'     => 'expired',
			] );

			return null;
		}

		if ( (int) ( $payload['user_id'] ?? -1 ) !== $user_id ) {

			$this->logger?->warning( 'preview_store: предпросмотр принадлежит другому пользователю', [
				'preview_id' => $preview_id,
				'option_key' => $option_key,
				'reason'     => 'user_mismatch',
			] );

			return null;
		}

		if ( (string) ( $payload['option_key'] ?? '' ) !== $option_key ) {

			$this->logger?->warning( 'preview_store: предпросмотр относится к другой опции', [
				'preview_id' => $preview_id,
				'option_key' => $option_key,
				'reason'     => 'option_mismatch',
			] );

			return null;
		}

		if ( ! isset( $payload['candidate'] ) || ! is_array( $payload['candidate'] ) || ! in_array( $payload['mode'] ?? '', [ 'merge', 'replace' ], true ) ) {

			$this->logger?->warning( 'preview_store: повреждённые данные предпросмотра', [
				'preview_id' => $preview_id,
				'option_key' => $option_key,
				'reason'     => 'expired',
			] );

			return null;
		}

		return $payload;
	}


	public function delete( string $preview_id ): void {

		if ( ! self::is_valid_id( $preview_id ) ) {

			return;
		}

		delete_transient( self::transient_key( $preview_id ) );

		$this->logger?->debug( 'preview_store: предпросмотр удалён', [
			'preview_id' => $preview_id,
		] );
	}
}
