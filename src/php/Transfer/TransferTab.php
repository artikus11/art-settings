<?php

namespace Art\Settings\Transfer;

use Art\Settings\Renderers\PageRenderer;
use Art\Settings\SettingsManager;

/**
 * Сбор данных и рендер вкладки «Экспорт/Импорт» (Transfer).
 *
 * Читает GET-параметры результата (ast_transfer_preview, ast_transfer_error,
 * ast_transfer_applied, ast_transfer_rolled_back) и транзиентный флеш
 * ast_transfer_notice_{user_id} (удаляет его после показа). Значения полей
 * в лог не пишутся; sensitive/excluded-поля в diff не попадают по построению.
 */
final class TransferTab {

	private SettingsManager $manager;

	private TransferService $service;

	private TransferLogger $logger;


	public function __construct(
		SettingsManager $manager,
		?TransferService $service = null,
		?TransferLogger $logger = null
	) {

		$this->manager = $manager;
		$this->logger  = $logger ?? new TransferLogger();
		$this->service = $service ?? new TransferService( $manager, $this->logger );
	}


	/**
	 * Рендерит вкладку через шаблон transfer.php.
	 */
	public function render( ?PageRenderer $renderer = null ): void {

		$renderer = $renderer ?? new PageRenderer( $this->manager->get_config(), $this->manager->get_repository() );
		$data     = $this->build();

		$this->logger->debug( 'tab: рендер вкладки «Экспорт/Импорт»', [
			'option_key'      => $this->manager->get_option_key(),
			'plugin'          => $this->manager->get_plugin_slug(),
			'has_preview'     => null !== $data['preview'],
			'has_backup'      => null !== $data['backup'],
			'excluded_count'  => count( $data['excluded_ids'] ),
			'sensitive_count' => count( $data['sensitive_ids'] ),
		] );

		$template_path = $renderer->get_template_path( 'transfer.php' );

		if ( ! file_exists( $template_path ) ) {

			$this->logger->error( 'tab: шаблон transfer.php не найден', [
				'option_key' => $this->manager->get_option_key(),
				'plugin'     => $this->manager->get_plugin_slug(),
			] );
		}

		$renderer->render_template( 'transfer.php', $data );
	}


	/**
	 * Данные для шаблона вкладки.
	 *
	 * @return array{
	 *     option_key:string,
	 *     plugin:string,
	 *     admin_post_url:string,
	 *     page_url:string,
	 *     actions:array<string, string>,
	 *     nonce_fields:array<string, string>,
	 *     nonces:array<string, string>,
	 *     transferable_count:int,
	 *     excluded_ids:list<string>,
	 *     sensitive_ids:list<string>,
	 *     max_file_size_label:string,
	 *     notices:list<array{type:string, message:string, strong:bool}>,
	 *     backup:array<string, mixed>|null,
	 *     preview:array<string, mixed>|null
	 * }
	 */
	public function build(): array {

		$option_key = $this->manager->get_option_key();
		$plugin     = $this->manager->get_plugin_slug();
		$user_id    = $this->user_id();
		$catalog    = TransferFieldCatalog::from_manager( $this->manager );

		$notices = $this->collect_notices( $user_id );
		$preview = null;

		$requested_preview_id = $this->requested_preview_id();

		if ( '' !== $requested_preview_id ) {

			$preview = $this->load_preview( $requested_preview_id, $user_id, $option_key );

			if ( null === $preview ) {

				$notices[] = [
					'type'    => 'warning',
					'message' => 'Предпросмотр истёк или не найден. Загрузите файл заново.',
					'strong'  => true,
				];
			}
		}

		$actions = [
			'export'   => TransferAdmin::ACTION_EXPORT,
			'preview'  => TransferAdmin::ACTION_PREVIEW,
			'apply'    => TransferAdmin::ACTION_APPLY,
			'rollback' => TransferAdmin::ACTION_ROLLBACK,
		];

		$nonce_fields = [];
		$nonces       = [];

		foreach ( array_keys( $actions ) as $key ) {

			$nonce_fields[ $key ] = TransferAdmin::nonce_field( $key );
			$nonces[ $key ]       = (string) wp_create_nonce( TransferAdmin::nonce_action_for( $key, $option_key ) );
		}

		$menu_slug = (string) ( $this->manager->get_config()['menu']['menu_slug'] ?? '' );

		return [
			'option_key'          => $option_key,
			'plugin'              => $plugin,
			'admin_post_url'      => admin_url( 'admin-post.php' ),
			'page_url'            => admin_url( 'admin.php' ) . '?' . http_build_query(
				[
					'page' => $menu_slug,
					'tab'  => 'transfer',
				]
			),
			'actions'             => $actions,
			'nonce_fields'        => $nonce_fields,
			'nonces'              => $nonces,
			'transferable_count'  => count( $catalog->transferable() ),
			'excluded_ids'        => $catalog->excluded_ids(),
			'sensitive_ids'       => $catalog->sensitive_ids(),
			'max_file_size_label' => '1 МБ',
			'notices'             => $notices,
			'backup'              => $this->format_backup( $this->service->backup_info() ),
			'preview'             => $preview,
		];
	}


	/**
	 * Данные активного предпросмотра для текущего пользователя и опции.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function load_preview( string $preview_id, int $user_id, string $option_key ): ?array {

		$payload = $this->service->store()->get( $preview_id, $user_id, $option_key );

		if ( null === $payload ) {

			return null;
		}

		$diff          = [];
		$changed_count = 0;

		foreach ( $this->service->applier()->build_diff( $payload['candidate'] ) as $row ) {

			[ $old_display, $old_code ] = $this->format_value( $row['old'] );
			[ $new_display, $new_code ] = $this->format_value( $row['new'] );
			$changed                    = (bool) ( $row['changed'] ?? false );

			if ( $changed ) {

				++$changed_count;
			}

			$diff[] = [
				'id'          => (string) $row['id'],
				'label'       => (string) $row['label'],
				'old_display' => $old_display,
				'old_code'    => $old_code,
				'new_display' => $new_display,
				'new_code'    => $new_code,
				'changed'     => $changed,
			];
		}

		$mode = (string) ( $payload['mode'] ?? 'merge' );

		return [
			'id'            => $preview_id,
			'mode'          => $mode,
			'mode_label'    => 'replace' === $mode ? 'Заменить (все переносимые поля)' : 'Дополнить (только поля из файла)',
			'diff'          => $diff,
			'warnings'      => array_values( array_map( 'strval', (array) ( $payload['warnings'] ?? [] ) ) ),
			'changed_count' => $changed_count,
		];
	}


	/**
	 * Значение поля для diff-таблицы: строка + признак JSON-кода.
	 *
	 * @return array{0:string, 1:bool}
	 */
	protected function format_value( mixed $value ): array {

		if ( is_array( $value ) || is_object( $value ) ) {

			$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
			$json  = function_exists( 'wp_json_encode' )
				? wp_json_encode( $value, $flags )
				: json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

			return [ false === $json ? '' : (string) $json, true ];
		}

		if ( is_bool( $value ) ) {

			return [ $value ? '1' : '0', false ];
		}

		if ( null === $value ) {

			return [ '', false ];
		}

		return [ (string) $value, false ];
	}


	/**
	 * Метаданные слота бэкапа для блока отката (без значений опции).
	 *
	 * @param array<string, mixed>|null $info
	 *
	 * @return array<string, mixed>|null
	 */
	protected function format_backup( ?array $info ): ?array {

		if ( null === $info ) {

			return null;
		}

		$created_at = (int) ( $info['created_at'] ?? 0 );

		return [
			'created_at'         => $created_at,
			'created_at_display' => gmdate( 'Y-m-d H:i:s', $created_at ) . ' UTC',
			'user_id'            => (int) ( $info['user_id'] ?? 0 ),
			'plugin_version'     => (string) ( $info['plugin_version'] ?? '' ),
		];
	}


	/**
	 * Флеш-сообщения (transient, удаляется после чтения) и GET-флаги результата.
	 *
	 * @return list<array{type:string, message:string, strong:bool}>
	 */
	protected function collect_notices( int $user_id ): array {

		$notices   = [];
		$messages  = TransferAdmin::error_messages();
		$flash_key = TransferAdmin::flash_key( $user_id );
		$flash     = function_exists( 'get_transient' ) ? get_transient( $flash_key ) : false;

		if ( is_array( $flash ) ) {

			if ( function_exists( 'delete_transient' ) ) {

				delete_transient( $flash_key );
			}

			$code = (string) ( $flash['error_code'] ?? '' );

			if ( '' !== $code ) {

				$notices[] = [
					'type'    => 'error',
					'message' => $messages[ $code ] ?? 'Ошибка импорта.',
					'strong'  => true,
				];
			}

			foreach ( (array) ( $flash['errors'] ?? [] ) as $line ) {

				$line = (string) $line;

				if ( '' !== $line && false === in_array( $line, [ (string) ( $messages[ $code ] ?? '' ) ], true ) ) {

					$notices[] = [
						'type'    => 'error',
						'message' => $line,
						'strong'  => false,
					];
				}
			}

			foreach ( (array) ( $flash['warnings'] ?? [] ) as $line ) {

				$line = (string) $line;

				if ( '' !== $line ) {

					$notices[] = [
						'type'    => 'warning',
						'message' => $line,
						'strong'  => false,
					];
				}
			}
		} else {

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- только чтение кода результата для показа уведомления; значение санитайзится TransferAdmin::sanitize_key( wp_unslash() ) строкой ниже.
			$error_raw  = $_GET['ast_transfer_error'] ?? '';
			$error_code = TransferAdmin::sanitize_key( wp_unslash( $error_raw ) );

			if ( '' !== $error_code ) {

				$notices[] = [
					'type'    => 'error',
					'message' => $messages[ $error_code ] ?? 'Ошибка импорта.',
					'strong'  => true,
				];
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- только чтение флага результата; значение санитайзится TransferAdmin::sanitize_key( wp_unslash() ) строкой ниже.
		$applied_raw = $_GET['ast_transfer_applied'] ?? '';
		$applied     = TransferAdmin::sanitize_key( wp_unslash( $applied_raw ) );

		if ( '1' === $applied ) {

			$notices[] = [
				'type'    => 'success',
				'message' => 'Импорт применён.',
				'strong'  => true,
			];
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- только чтение флага результата; значение санитайзится TransferAdmin::sanitize_key( wp_unslash() ) строкой ниже.
		$rolled_back_raw = $_GET['ast_transfer_rolled_back'] ?? '';
		$rolled_back     = TransferAdmin::sanitize_key( wp_unslash( $rolled_back_raw ) );

		if ( '1' === $rolled_back ) {

			$notices[] = [
				'type'    => 'success',
				'message' => 'Настройки восстановлены из резервной копии.',
				'strong'  => true,
			];
		}

		return $notices;
	}


	protected function requested_preview_id(): string {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- id проверяется по формату в TransferPreviewStore::is_valid_id(); wp_unslash() ниже.
		$raw = sanitize_text_field( wp_unslash( $_GET['ast_transfer_preview'] ?? '' ) );

		return TransferPreviewStore::is_valid_id( (string) $raw ) ? (string) $raw : '';
	}


	protected function user_id(): int {

		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}
}
