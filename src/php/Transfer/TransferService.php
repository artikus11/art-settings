<?php

namespace Art\Settings\Transfer;

use Art\Settings\SettingsManager;

/**
 * Headless-фасад механизма Transfer: export / preview из JSON / apply /
 * discard_preview / rollback / backup_info. Не обращается к $_POST, $_FILES
 * и admin_url — используется и admin-post-обработчиком (TransferAdmin),
 * и CLI-обёрткой плагина.
 */
final class TransferService {

	public const DEFAULT_MODE = 'merge';

	private SettingsManager $manager;

	private TransferLogger $logger;

	private TransferPreviewStore $store;

	private TransferApplier $applier;

	private TransferExporter $exporter;


	public function __construct(
		SettingsManager $manager,
		?TransferLogger $logger = null,
		?TransferPreviewStore $store = null
	) {

		$this->manager  = $manager;
		$this->logger   = $logger ?? new TransferLogger();
		$this->store    = $store ?? new TransferPreviewStore( $this->logger );
		$this->applier  = new TransferApplier( $manager, $this->store, $this->logger );
		$this->exporter = new TransferExporter( $manager, null, $this->logger );
	}


	public function manager(): SettingsManager {

		return $this->manager;
	}


	public function logger(): TransferLogger {

		return $this->logger;
	}


	public function store(): TransferPreviewStore {

		return $this->store;
	}


	public function applier(): TransferApplier {

		return $this->applier;
	}


	public function exporter(): TransferExporter {

		return $this->exporter;
	}


	public static function max_file_size(): int {

		return TransferSchema::MAX_FILE_SIZE;
	}


	public function export_json(): string {

		$json = $this->exporter->export_json();

		$this->logger->info( 'service: экспорт настроек выполнен', [
			'operation'  => 'export',
			'option_key' => $this->manager->get_option_key(),
			'plugin'     => $this->manager->get_plugin_slug(),
			'ok'         => true,
			'bytes'      => strlen( $json ),
		] );

		return $json;
	}


	public function suggested_filename(): string {

		return $this->exporter->suggested_filename();
	}


	/**
	 * Полный разбор файла и предпросмотр импорта.
	 *
	 * @param string $json    JSON конверта из файла.
	 * @param string $mode    merge|replace; пустая строка → merge.
	 * @param int    $user_id ID пользователя, привязанный к предпросмотру.
	 *
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, warnings?:list<string>, preview_id?:string, diff?:list<array<string, mixed>>, mode?:string, ignored?:array<string, string>}
	 */
	public function preview_from_json( string $json, string $mode, int $user_id ): array {

		$option_key = $this->manager->get_option_key();
		$plugin     = $this->manager->get_plugin_slug();
		$mode       = '' === trim( $mode ) ? self::DEFAULT_MODE : $mode;

		if ( ! in_array( $mode, [ 'merge', 'replace' ], true ) ) {

			$this->logger->error( 'service: preview — недопустимый режим импорта', [
				'operation'  => 'preview',
				'option_key' => $option_key,
				'ok'         => false,
				'error_code' => 'invalid_mode',
			] );

			return [
				'ok'         => false,
				'error_code' => 'invalid_mode',
				'errors'     => [ 'Недопустимый режим импорта.' ],
				'warnings'   => [],
			];
		}

		$decoded = TransferSchema::decode( $json, $this->logger );

		if ( ! $decoded['ok'] ) {

			$this->logger->error( 'service: preview — отказ разбора файла', [
				'operation'  => 'preview',
				'option_key' => $option_key,
				'ok'         => false,
				'error_code' => $decoded['error_code'],
				'errors'     => count( $decoded['errors'] ),
			] );

			return [
				'ok'         => false,
				'error_code' => $decoded['error_code'],
				'errors'     => $decoded['errors'],
				'warnings'   => [],
			];
		}

		$target = TransferSchema::validate_target( $decoded['envelope'], $option_key, $plugin, $this->logger );

		if ( ! $target['ok'] ) {

			$this->logger->error( 'service: preview — файл предназначен другому получателю', [
				'operation'  => 'preview',
				'option_key' => $option_key,
				'plugin'     => $plugin,
				'ok'         => false,
				'error_code' => $target['error_code'],
				'errors'     => count( $target['errors'] ),
			] );

			return [
				'ok'         => false,
				'error_code' => $target['error_code'],
				'errors'     => $target['errors'],
				'warnings'   => [],
			];
		}

		$result = $this->applier->preview( $decoded['envelope'], $mode, $user_id );

		$this->logger->info( 'service: preview завершён', [
			'operation'      => 'preview',
			'option_key'     => $option_key,
			'plugin'         => $plugin,
			'ok'             => $result['ok'],
			'mode'           => $mode,
			'error_code'     => (string) ( $result['error_code'] ?? '' ),
			'errors_count'   => count( $result['errors'] ?? [] ),
			'warnings_count' => count( $result['warnings'] ?? [] ),
			'preview_id'     => (string) ( $result['preview_id'] ?? '' ),
			'user_id'        => $user_id,
		] );

		if ( ! $result['ok'] ) {

			$this->logger->error( 'service: preview — импорт заблокирован', [
				'operation'    => 'preview',
				'option_key'   => $option_key,
				'ok'           => false,
				'error_code'   => (string) ( $result['error_code'] ?? '' ),
				'errors_count' => count( $result['errors'] ?? [] ),
			] );
		}

		return $result;
	}


	/**
	 * Применение подтверждённого предпросмотра к опции своего менеджера.
	 *
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, mode?:string, updated_fields?:list<string>, backup_created?:bool}
	 */
	public function apply( string $preview_id, int $user_id ): array {

		$result = $this->applier->apply( $preview_id, $user_id, $this->manager->get_option_key() );

		$this->logger->info( 'service: apply завершён', [
			'operation'    => 'apply',
			'option_key'   => $this->manager->get_option_key(),
			'ok'           => $result['ok'],
			'error_code'   => (string) ( $result['error_code'] ?? '' ),
			'preview_id'   => $preview_id,
			'user_id'      => $user_id,
			'mode'         => (string) ( $result['mode'] ?? '' ),
			'fields_count' => count( $result['updated_fields'] ?? [] ),
		] );

		if ( ! $result['ok'] ) {

			$this->logger->error( 'service: apply — отказ', [
				'operation'    => 'apply',
				'option_key'   => $this->manager->get_option_key(),
				'ok'           => false,
				'error_code'   => (string) ( $result['error_code'] ?? '' ),
				'errors_count' => count( $result['errors'] ?? [] ),
			] );
		}

		return $result;
	}


	public function discard_preview( string $preview_id ): void {

		$this->store->delete( $preview_id );

		$this->logger->debug( 'service: предпросмотр отброшен', [
			'operation'  => 'discard_preview',
			'option_key' => $this->manager->get_option_key(),
			'preview_id' => $preview_id,
		] );
	}


	/**
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, restored_at?:int}
	 */
	public function rollback( int $user_id ): array {

		$result = $this->applier->rollback( $user_id, $this->manager->get_option_key() );

		$this->logger->info( 'service: rollback завершён', [
			'operation'  => 'rollback',
			'option_key' => $this->manager->get_option_key(),
			'ok'         => $result['ok'],
			'error_code' => (string) ( $result['error_code'] ?? '' ),
			'user_id'    => $user_id,
		] );

		if ( ! $result['ok'] ) {

			$this->logger->error( 'service: rollback — отказ', [
				'operation'  => 'rollback',
				'option_key' => $this->manager->get_option_key(),
				'ok'         => false,
				'error_code' => (string) ( $result['error_code'] ?? '' ),
			] );
		}

		return $result;
	}


	/**
	 * @return array{created_at:int, user_id:int, mode:string, plugin_version:string}|null
	 */
	public function backup_info(): ?array {

		return $this->applier->backup_info( $this->manager->get_option_key() );
	}
}
