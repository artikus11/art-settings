<?php

namespace Art\Settings\Transfer;

use Art\Settings\SettingsManager;

/**
 * Admin-post-обработчики вкладки «Экспорт/Импорт» (export / preview /
 * apply / rollback).
 *
 * Барьеры: capability из menu.capability (default manage_options);
 * совпадение option_key из POST со своим (чужие обработчики молча
 * возвращаются); nonce с option_key в action; загрузка только через
 * $_FILES с UPLOAD_ERR_OK/is_uploaded_file/лимитом 1 МБ, файл читается
 * в память и не сохраняется в uploads.
 *
 * Логика разделена на process_* (возвращают результат: download/redirect/
 * skip/forbidden, тестируемые без exit) и handle_* (отправляют ответ/редирект
 * и завершают запрос).
 */
final class TransferAdmin {

	public const ACTION_EXPORT = 'art_settings_transfer_export';

	public const ACTION_PREVIEW = 'art_settings_transfer_preview';

	public const ACTION_APPLY = 'art_settings_transfer_apply';

	public const ACTION_ROLLBACK = 'art_settings_transfer_rollback';

	public const NONCE_FIELD = '_ast_transfer_nonce';

	public const OPTION_FIELD = 'option_key';

	public const FILE_FIELD = 'transfer_file';

	public const MODE_FIELD = 'transfer_mode';

	public const FLASH_PREFIX = 'ast_transfer_notice_';

	private const ABORT = 'skip';

	private SettingsManager $manager;

	private TransferLogger $logger;

	/**
	 * @var callable(string): bool
	 */
	protected $upload_check;


	/**
	 * @param SettingsManager           $manager      Менеджер настроек плагина.
	 * @param TransferLogger|null       $logger       Логгер Transfer.
	 * @param callable(string): bool|null $upload_check Проверка загрузки (default is_uploaded_file).
	 */
	public function __construct( SettingsManager $manager, ?TransferLogger $logger = null, ?callable $upload_check = null ) {

		$this->manager      = $manager;
		$this->logger       = $logger ?? new TransferLogger();
		$this->upload_check = $upload_check ?? static fn( string $path ): bool => is_uploaded_file( $path );
	}


	public function register(): void {

		add_action( 'admin_post_' . self::ACTION_EXPORT, [ $this, 'handle_export' ] );
		add_action( 'admin_post_' . self::ACTION_PREVIEW, [ $this, 'handle_preview' ] );
		add_action( 'admin_post_' . self::ACTION_APPLY, [ $this, 'handle_apply' ] );
		add_action( 'admin_post_' . self::ACTION_ROLLBACK, [ $this, 'handle_rollback' ] );
	}


	public function nonce_action( string $action ): string {

		return self::nonce_action_for( $action, $this->manager->get_option_key() );
	}


	public static function nonce_action_for( string $action, string $option_key ): string {

		return 'art_settings_transfer_' . $action . '_' . $option_key;
	}


	public static function nonce_field_name(): string {

		return self::NONCE_FIELD;
	}


	/**
	 * Имя поля nonce для конкретного действия: разные действия в одной
	 * форме (кнопки formaction) не должны перетирать nonce друг друга.
	 */
	public static function nonce_field( string $action ): string {

		return self::NONCE_FIELD . '_' . $action;
	}


	public static function flash_key( int $user_id ): string {

		return self::FLASH_PREFIX . $user_id;
	}


	/**
	 * Словарь кодов ошибок → тексты (без подстановки сырых данных).
	 *
	 * @return array<string, string>
	 */
	public static function error_messages(): array {

		return [
			'forbidden'      => 'Недостаточно прав.',
			'bad_nonce'      => 'Сессия устарела. Обновите страницу и повторите действие.',
			'no_file'        => 'Файл настроек не выбран.',
			'upload_error'   => 'Не удалось загрузить файл настроек.',
			'too_large'      => 'Файл настроек превышает лимит 1 МБ.',
			'empty'          => 'Файл настроек пуст.',
			'invalid_json'   => 'Файл настроек не является корректным JSON.',
			'schema'         => 'Неподдерживаемая схема файла настроек.',
			'version'        => 'Неподдерживаемая версия формата файла настроек.',
			'structure'      => 'Нарушена структура файла настроек.',
			'target'         => 'Файл настроек предназначен для другого плагина или опции.',
			'invalid_values' => 'Файл содержит недопустимые значения полей.',
			'invalid_mode'   => 'Недопустимый режим импорта.',
			'expired'        => 'Предпросмотр истёк или не найден. Загрузите файл заново.',
			'no_backup'      => 'Резервная копия не найдена.',
			'not_confirmed'  => 'Действие не подтверждено.',
			'backup_failed'  => 'Не удалось сохранить резервную копию настроек.',
			'update_failed'  => 'Не удалось сохранить настройки.',
		];
	}


	/**
	 * Проверка прав/nonce/принадлежности запроса этому менеджеру.
	 *
	 * @return string|null null — можно продолжать; ABORT — запрос чужой
	 *                     (вернуться молча); иной код — код отказа.
	 */
	public function authorize( string $action ): ?string {

		$capability = $this->manager->get_config()['menu']['capability'] ?? 'manage_options';

		if ( ! current_user_can( $capability ) ) {

			$this->logger->warning( 'admin: отказ — недостаточно прав', [
				'action'     => $action,
				'option_key' => $this->manager->get_option_key(),
				'user_id'    => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			] );

			if ( function_exists( 'wp_die' ) ) {

				wp_die( esc_html( self::error_messages()['forbidden'] ) );
			}

			return 'forbidden';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- nonce проверяется ниже; значение санитайзится на следующей строке.
		$raw_option_key = $_POST[ self::OPTION_FIELD ] ?? '';
		$option_key     = self::sanitize_key( wp_unslash( $raw_option_key ) );

		if ( $option_key !== $this->manager->get_option_key() ) {

			// Чужой запрос: обработчик другого плагина на этом же хуке.
			return self::ABORT;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce проверяется следующей строкой; значение проверяется wp_verify_nonce().
		$nonce = (string) wp_unslash( $_POST[ self::nonce_field( $action ) ] ?? $_POST[ self::NONCE_FIELD ] ?? '' );

		if ( ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( $nonce, $this->nonce_action( $action ) ) ) {

			$this->logger->warning( 'admin: отказ — неверный nonce', [
				'action'     => $action,
				'option_key' => $this->manager->get_option_key(),
				'user_id'    => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			] );

			return 'bad_nonce';
		}

		return null;
	}


	/**
	 * Экспорт: формирует ответ download (JSON + имя файла).
	 *
	 * @return array{type:string, body?:string, filename?:string, url?:string, error_code?:string}
	 */
	public function process_export(): array {

		$auth = $this->authorize( 'export' );

		if ( null !== $auth ) {

			return $this->auth_failure( $auth );
		}

		$service = $this->service();
		$json    = $service->export_json();
		$file    = $service->suggested_filename();

		$this->logger->info( 'admin: export выполнен', [
			'action'     => self::ACTION_EXPORT,
			'option_key' => $this->manager->get_option_key(),
			'user_id'    => $this->user_id(),
			'bytes'      => strlen( $json ),
		] );

		return [
			'type'     => 'download',
			'body'     => $json,
			'filename' => $file,
		];
	}


	public function handle_export(): void {

		$result = $this->process_export();

		if ( 'download' === $result['type'] ) {

			$this->send_download( (string) $result['body'], (string) $result['filename'] );

			return;
		}

		$this->finish( $result );
	}


	/**
	 * Предпросмотр импорта из загруженного файла.
	 *
	 * @return array{type:string, url?:string, preview_id?:string, error_code?:string}
	 */
	public function process_preview(): array {

		$auth = $this->authorize( 'preview' );

		if ( null !== $auth ) {

			return $this->auth_failure( $auth );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce проверен в authorize() выше; $_FILES проверяется по upload-статусу и размеру.
		$file = $_FILES[ self::FILE_FIELD ] ?? null;

		if ( ! is_array( $file ) ) {

			return $this->flash_error( 'no_file' );
		}

		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

		if ( UPLOAD_ERR_OK !== $error ) {

			$code = UPLOAD_ERR_NO_FILE === $error ? 'no_file' : 'upload_error';

			$this->logger->warning( 'admin: отказ загрузки файла', [
				'action'        => self::ACTION_PREVIEW,
				'option_key'    => $this->manager->get_option_key(),
				'user_id'       => $this->user_id(),
				'error_code'    => $code,
				'upload_status' => $error,
			] );

			return $this->flash_error( $code );
		}

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );

		if ( '' === $tmp_name || ! ( $this->upload_check )( $tmp_name ) ) {

			return $this->flash_error( 'upload_error' );
		}

		$declared_size = (int) ( $file['size'] ?? 0 );
		$actual_size   = is_readable( $tmp_name ) ? (int) filesize( $tmp_name ) : 0;

		if ( $declared_size > TransferSchema::MAX_FILE_SIZE || $actual_size > TransferSchema::MAX_FILE_SIZE ) {

			$this->logger->warning( 'admin: отказ — файл превышает лимит', [
				'action'     => self::ACTION_PREVIEW,
				'option_key' => $this->manager->get_option_key(),
				'user_id'    => $this->user_id(),
				'error_code' => 'too_large',
				'file_size'  => max( $declared_size, $actual_size ),
			] );

			return $this->flash_error( 'too_large' );
		}

		$content = file_get_contents( $tmp_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $content ) {

			return $this->flash_error( 'upload_error' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- nonce проверен в authorize() выше; значение санитайзится sanitize_key( wp_unslash() ) на следующей строке.
		$raw_mode = $_POST[ self::MODE_FIELD ] ?? 'merge';
		$mode     = self::sanitize_key( wp_unslash( $raw_mode ) );

		if ( ! in_array( $mode, [ 'merge', 'replace' ], true ) ) {

			$mode = 'merge';
		}

		$result = $this->service()->preview_from_json( $content, $mode, $this->user_id() );

		if ( ! $result['ok'] ) {

			return $this->flash_result_error(
				(string) ( $result['error_code'] ?? 'structure' ),
				$result['errors'] ?? [],
				$result['warnings'] ?? []
			);
		}

		$preview_id = (string) $result['preview_id'];

		$this->logger->info( 'admin: preview готов', [
			'action'         => self::ACTION_PREVIEW,
			'option_key'     => $this->manager->get_option_key(),
			'user_id'        => $this->user_id(),
			'preview_id'     => $preview_id,
			'mode'           => $mode,
			'fields_count'   => count( $result['diff'] ?? [] ),
			'warnings_count' => count( $result['warnings'] ?? [] ),
		] );

		return [
			'type'       => 'redirect',
			'url'        => $this->page_url(
				[
					'tab'                  => 'transfer',
					'ast_transfer_preview' => $preview_id,
				]
			),
			'preview_id' => $preview_id,
		];
	}


	public function handle_preview(): void {

		$this->finish( $this->process_preview() );
	}


	/**
	 * Применение подтверждённого предпросмотра.
	 *
	 * @return array{type:string, url?:string, error_code?:string}
	 */
	public function process_apply(): array {

		$auth = $this->authorize( 'apply' );

		if ( null !== $auth ) {

			return $this->auth_failure( $auth );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce проверен в authorize() выше.
		$preview_id = sanitize_text_field( wp_unslash( $_POST['preview_id'] ?? '' ) );
		$result     = $this->service()->apply( $preview_id, $this->user_id() );

		if ( ! $result['ok'] ) {

			return $this->flash_result_error(
				(string) ( $result['error_code'] ?? 'expired' ),
				$result['errors'] ?? [],
				[]
			);
		}

		$this->logger->info( 'admin: apply выполнен', [
			'action'       => self::ACTION_APPLY,
			'option_key'   => $this->manager->get_option_key(),
			'user_id'      => $this->user_id(),
			'preview_id'   => $preview_id,
			'mode'         => (string) ( $result['mode'] ?? '' ),
			'fields_count' => count( $result['updated_fields'] ?? [] ),
		] );

		return [
			'type' => 'redirect',
			'url'  => $this->page_url(
				[
					'tab'                  => 'transfer',
					'ast_transfer_applied' => '1',
				]
			),
		];
	}


	public function handle_apply(): void {

		$this->finish( $this->process_apply() );
	}


	/**
	 * Откат последнего replace.
	 *
	 * @return array{type:string, url?:string, error_code?:string}
	 */
	public function process_rollback(): array {

		$auth = $this->authorize( 'rollback' );

		if ( null !== $auth ) {

			return $this->auth_failure( $auth );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- nonce проверен в authorize() выше; значение санитайзится sanitize_key( wp_unslash() ) на следующей строке.
		$raw_confirm = $_POST['confirm_rollback'] ?? '';
		$confirmed   = self::sanitize_key( wp_unslash( $raw_confirm ) ) === '1';

		if ( ! $confirmed ) {

			return $this->flash_error( 'not_confirmed' );
		}

		$result = $this->service()->rollback( $this->user_id() );

		if ( ! $result['ok'] ) {

			return $this->flash_result_error(
				(string) ( $result['error_code'] ?? 'no_backup' ),
				$result['errors'] ?? [],
				[]
			);
		}

		$this->logger->info( 'admin: rollback выполнен', [
			'action'     => self::ACTION_ROLLBACK,
			'option_key' => $this->manager->get_option_key(),
			'user_id'    => $this->user_id(),
		] );

		return [
			'type' => 'redirect',
			'url'  => $this->page_url(
				[
					'tab'                      => 'transfer',
					'ast_transfer_rolled_back' => '1',
				]
			),
		];
	}


	public function handle_rollback(): void {

		$this->finish( $this->process_rollback() );
	}


	/**
	 * Формирует ответ-скачивание JSON (http-заголовки) и выводит тело.
	 * В тестах не вызывается (тестируется process_export()/send_download()).
	 */
	public function send_download( string $json, string $filename ): void {

		$filename = str_replace( [ "\r", "\n", '"' ], '', $filename );

		if ( ! headers_sent() ) {

			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . strlen( $json ) );
			header( 'Cache-Control: no-store, no-cache, must-revalidate' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-файл, отдаётся как attachment с no-store/nosniff

		$this->terminate();
	}


	protected function service(): TransferService {

		return new TransferService( $this->manager, $this->logger );
	}


	protected function terminate(): void {

		exit;
	}


	protected function user_id(): int {

		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}


	protected function page_url( array $args = [] ): string {

		$base = admin_url( 'admin.php' );
		$args = array_merge(
			[
				'page' => (string) ( $this->manager->get_config()['menu']['menu_slug'] ?? '' ),
			],
			$args
		);

		return $base . '?' . http_build_query( $args );
	}


	/**
	 * Результат GUI-отказа авторизации (skip — молча, иные — редирект с кодом).
	 *
	 * @return array{type:string, url?:string, error_code?:string}
	 */
	protected function auth_failure( string $code ): array {

		if ( self::ABORT === $code ) {

			return [ 'type' => self::ABORT ];
		}

		if ( 'forbidden' === $code ) {

			// wp_die() уже прервал запрос; сюда попадаем только без wp_die (тесты).
			return [
				'type'       => 'redirect',
				'url'        => $this->page_url(
					[
						'tab'                => 'transfer',
						'ast_transfer_error' => 'forbidden',
					]
				),
				'error_code' => 'forbidden',
			];
		}

		return $this->flash_result_error( $code, [], [] );
	}


	/**
	 * @return array{type:string, url:string, error_code:string}
	 */
	protected function flash_error( string $code ): array {

		return $this->flash_result_error( $code, [], [] );
	}


	/**
	 * Сохраняет флеш-сообщение (для вкладки TransferTab) и возвращает редирект.
	 *
	 * @param string $code     Код ошибки (фиксированный словарь).
	 * @param array  $errors   Список ошибок (без значений полей).
	 * @param array  $warnings Предупреждения.
	 *
	 * @return array{type:string, url:string, error_code:string}
	 */
	protected function flash_result_error( string $code, array $errors, array $warnings ): array {

		$user_id = $this->user_id();
		$notice  = [
			'type'       => 'error',
			'error_code' => $code,
			'errors'     => array_values( array_map( 'strval', $errors ) ),
			'warnings'   => array_values( array_map( 'strval', $warnings ) ),
			'created_at' => time(),
		];

		if ( function_exists( 'set_transient' ) ) {

			set_transient( self::flash_key( $user_id ), $notice, TransferSchema::PREVIEW_TTL );
		}

		$this->logger->warning( 'admin: ошибка обработчика', [
			'option_key' => $this->manager->get_option_key(),
			'user_id'    => $user_id,
			'error_code' => $code,
			'errors'     => count( $errors ),
			'warnings'   => count( $warnings ),
		] );

		return [
			'type'       => 'redirect',
			'url'        => $this->page_url(
				[
					'tab'                => 'transfer',
					'ast_transfer_error' => $code,
				]
			),
			'error_code' => $code,
		];
	}


	/**
	 * Завершение запроса по результату process_*: редирект или тихий выход.
	 *
	 * @param array $result Результат process_*.
	 */
	protected function finish( array $result ): void {

		if ( 'redirect' === ( $result['type'] ?? '' ) && function_exists( 'wp_safe_redirect' ) ) {

			wp_safe_redirect( (string) $result['url'] );
			$this->terminate();

			return;
		}

		if ( self::ABORT === ( $result['type'] ?? '' ) ) {

			return;
		}

		if ( isset( $result['url'] ) ) {

			// Запасной путь без wp_safe_redirect (теоретический).
			return;
		}
	}


	public static function sanitize_key( mixed $value ): string {

		if ( function_exists( 'sanitize_key' ) ) {

			return (string) sanitize_key( (string) $value );
		}

		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}
}
