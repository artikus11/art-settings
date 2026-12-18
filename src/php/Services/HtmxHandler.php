<?php

namespace Art\Settings\Services;

class HtmxHandler {

	protected array $config;


	public function __construct( array $config ) {

		$this->config = $config;
	}


	/**
	 * Регистрирует admin-ajax хук для HTMX-колбеков страницы настроек.
	 */
	public function register(): void {

		add_action( 'wp_ajax_art_settings_htmx', [ $this, 'handle' ] );
	}


	/**
	 * Точка входа admin-ajax: nonce, capability, диспатч колбека.
	 *
	 * Поток: nonce → resolve колбека → capability колбека → вызов.
	 * Колбек может быть plain callable (capability из menu.capability)
	 * или дескриптором ['callback' => callable, 'capability' => string].
	 * Неизвестный action: у пользователя без базовой capability — 403
	 * (не раскрываем существование actions), у админа — 400.
	 */
	public function handle(): void {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce проверяется ниже в этом же методе.
		$nonce = sanitize_text_field( wp_unslash( $_POST['ast_nonce'] ?? '' ) );

		if ( ! $this->is_valid_nonce( $nonce ) ) {
			$this->error_log( 'nonce verification failed' );
			wp_send_json_error( [ 'message' => 'Invalid nonce.' ], 403 );

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce проверен выше.
		$action = sanitize_key( wp_unslash( $_POST['ast_action'] ?? '' ) );

		$base_capability = (string) ( $this->config['menu']['capability'] ?? 'manage_options' );

		$descriptor = $this->resolve_descriptor( $action );

		if ( null === $descriptor ) {
			if ( ! current_user_can( $base_capability ) ) {
				$this->error_log( 'insufficient capability' );
				wp_send_json_error( [ 'message' => 'Forbidden.' ], 403 );

				return;
			}

			$this->error_log( sprintf( 'callback not found action=%s', $action ) );
			wp_send_json_error( [ 'message' => sprintf( 'Unknown action: %s', $action ) ], 400 );

			return;
		}

		if ( ! current_user_can( $descriptor['capability'] ) ) {
			$this->error_log( 'insufficient capability' );
			wp_send_json_error( [ 'message' => 'Forbidden.' ], 403 );

			return;
		}

		$args = $this->resolve_args();

		$result = call_user_func( $descriptor['callback'], $args );

		wp_send_json_success( [ 'result' => $result ] );
	}


	protected function is_valid_nonce( string $nonce ): bool {

		return '' !== $nonce && (bool) wp_verify_nonce( $nonce, 'art_settings_htmx' );
	}


	/**
	 * Ищет колбек: сначала в конфиге, затем через фильтр art_settings_htmx_callbacks.
	 *
	 * @return callable|array{callback: callable, capability?: string}|null
	 */
	protected function resolve_callback( string $action ): mixed {

		$configured = $this->config['htmx_callbacks'] ?? [];

		if ( is_array( $configured ) && isset( $configured[ $action ] ) ) {
			return $configured[ $action ];
		}

		$merged = $this->collect_callbacks();

		return $merged[ $action ] ?? null;
	}


	/**
	 * Нормализует запись карты колбеков в дескриптор.
	 *
	 * Поддерживаются два формата:
	 *  - plain callable — capability из menu.capability (обратная совместимость);
	 *  - дескриптор ['callback' => callable, 'capability' => string] — собственная
	 *    capability колбека (capability опциональна, по умолчанию базовая).
	 *
	 * Невалидная запись (не callable и не дескриптор с callable) → null:
	 * обрабатывается как «колбек не найден».
	 *
	 * @return array{callback: callable, capability: string}|null
	 */
	protected function resolve_descriptor( string $action ): ?array {

		$entry   = $this->resolve_callback( $action );
		$default = (string) ( $this->config['menu']['capability'] ?? 'manage_options' );

		if ( is_callable( $entry ) ) {
			return [
				'callback'   => $entry,
				'capability' => $default,
			];
		}

		if ( is_array( $entry ) && isset( $entry['callback'] ) && is_callable( $entry['callback'] ) ) {
			$capability = isset( $entry['capability'] ) && is_string( $entry['capability'] ) && '' !== $entry['capability']
				? $entry['capability']
				: $default;

			return [
				'callback'   => $entry['callback'],
				'capability' => $capability,
			];
		}

		return null;
	}


	/**
	 * Карта колбеков всех плагинов сети через фильтр art_settings_htmx_callbacks.
	 *
	 * Конвенция подписчика — merge: он принимает входящую карту и возвращает
	 * array_merge( $maps, $own_map ). Тогда apply_filters собирает карты всех
	 * подписчиков независимо от порядка загрузки плагинов и от того, чья копия
	 * роутера выиграла автолоад (либа ездит в vendor каждого skl-плагина).
	 *
	 * Записи карты: plain callable или дескриптор
	 * ['callback' => callable, 'capability' => string].
	 *
	 * @return array<string, callable|array{callback: callable, capability?: string}>
	 */
	protected function collect_callbacks(): array {

		$filtered = apply_filters( 'art_settings_htmx_callbacks', [] );

		return is_array( $filtered ) ? $filtered : [];
	}


	/**
	 * Аргументы колбека из POST (ассоц. массив без служебных ключей).
	 */
	protected function resolve_args(): array {

		$args = [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce проверен в handle().
		foreach ( $_POST as $key => $value ) {
			if ( in_array( $key, [ 'action', 'ast_action', 'ast_nonce' ], true ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$args[ $key ] = array_map( static function ( $item ): string {

					return sanitize_text_field( wp_unslash( $item ?? '' ) );
				}, $value );
			} else {
				$args[ $key ] = sanitize_text_field( wp_unslash( $value ?? '' ) );
			}
		}

		return $args;
	}


	protected function error_log( string $message ): void {

		error_log( sprintf( '[art-settings][htmx][error] %s', $message ) );
	}
}
