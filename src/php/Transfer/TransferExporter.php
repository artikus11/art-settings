<?php

namespace Art\Settings\Transfer;

use Art\Settings\SettingsManager;
use RuntimeException;

/**
 * Экспорт переносимых настроек в конверт Transfer.
 *
 * В файл попадают только поля из белого списка TransferFieldCatalog
 * (зарегистрированные, не sensitive, не excluded, не Button). Ключи опции,
 * не входящие в каталог, в экспорт не попадают даже если присутствуют в БД —
 * критично для защиты секретов.
 */
final class TransferExporter {

	private SettingsManager $manager;

	private ?TransferFieldCatalog $catalog;

	private TransferLogger $logger;


	public function __construct(
		SettingsManager $manager,
		?TransferFieldCatalog $catalog = null,
		?TransferLogger $logger = null
	) {

		$this->manager = $manager;
		$this->catalog = $catalog;
		$this->logger  = $logger ?? new TransferLogger();
	}


	/**
	 * @return array<string, mixed>
	 */
	public function export_array(): array {

		$catalog = $this->catalog ?? TransferFieldCatalog::from_manager( $this->manager );
		$option  = $this->manager->get_repository()->get();
		$fields  = [];

		foreach ( $catalog->transferable() as $field_id => $field ) {

			$fields[ $field_id ] = array_key_exists( $field_id, $option )
				? $option[ $field_id ]
				: $field->get_default();
		}

		$envelope = TransferSchema::build_envelope(
			$this->manager->get_option_key(),
			$this->manager->get_plugin_slug(),
			(string) ( $this->manager->get_config()['plugin_version'] ?? '' ),
			$fields
		);

		$this->logger->debug( 'export: конверт собран', [
			'option_key'    => $envelope['option_key'],
			'plugin'        => $envelope['plugin'],
			'fields_count'  => count( $fields ),
			'fields'        => TransferLogger::field_names( $fields ),
			'excluded_ids'  => $catalog->excluded_ids(),
			'sensitive_ids' => $catalog->sensitive_ids(),
		] );

		return $envelope;
	}


	public function export_json(): string {

		$envelope = $this->export_array();

		try {

			$json = TransferSchema::encode( $envelope );
		} catch ( RuntimeException $e ) {

			$this->logger->error( 'export: не удалось сериализовать настройки в JSON', [
				'option_key' => $this->manager->get_option_key(),
				'plugin'     => $this->manager->get_plugin_slug(),
				'error'      => $e->getMessage(),
			] );

			throw $e;
		}

		$this->logger->info( 'export: JSON сформирован', [
			'option_key'   => $envelope['option_key'],
			'plugin'       => $envelope['plugin'],
			'fields_count' => count( $envelope['fields'] ),
			'bytes'        => strlen( $json ),
		] );

		return $json;
	}


	public function suggested_filename(): string {

		$plugin     = sanitize_file_name( $this->manager->get_plugin_slug() );
		$option_key = sanitize_file_name( $this->manager->get_option_key() );
		$filename   = sprintf( '%s-%s-%s.json', $plugin, $option_key, gmdate( 'Ymd-His' ) );

		return sanitize_file_name( $filename );
	}
}
