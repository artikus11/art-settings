<?php

namespace Art\Settings\Transfer;

use Art\Settings\Fields\Field;
use Art\Settings\SettingsManager;

/**
 * Применение импорта настроек: расчёт кандидата (merge/replace), diff,
 * предпросмотр с сохранением в transient, запись через один repository->update(),
 * бэкап перед replace и откат последнего replace.
 *
 * Чужие/незарегистрированные/sensitive/excluded ключи опции не затрагиваются;
 * repository->reset()/delete() не вызываются. Значения полей и содержимое
 * бэкапа в лог не пишутся.
 */
final class TransferApplier {

	private SettingsManager $manager;

	private TransferPreviewStore $store;

	private TransferLogger $logger;

	private TransferValidator $validator;


	public function __construct(
		SettingsManager $manager,
		?TransferPreviewStore $store = null,
		?TransferLogger $logger = null
	) {

		$this->manager   = $manager;
		$this->logger    = $logger ?? new TransferLogger();
		$this->store     = $store ?? new TransferPreviewStore( $this->logger );
		$this->validator = new TransferValidator( $this->logger );
	}


	public function logger(): TransferLogger {

		return $this->logger;
	}


	public function store(): TransferPreviewStore {

		return $this->store;
	}


	public function catalog(): TransferFieldCatalog {

		return TransferFieldCatalog::from_manager( $this->manager );
	}


	/**
	 * Расчёт итогового набора переносимых полей для записи.
	 *
	 * Режим merge — только ключи из файла (санитайзнутые валидатором);
	 * режим replace — все переносимые поля: из файла либо sanitize(default).
	 *
	 * @param array  $sanitized_fields Поля из файла (уже после sanitize()).
	 * @param string $mode             merge|replace.
	 *
	 * @return array
	 *
	 * @throws \InvalidArgumentException При недопустимом режиме.
	 */
	public function compute_candidate( array $sanitized_fields, string $mode ): array {

		if ( ! in_array( $mode, [ 'merge', 'replace' ], true ) ) {

			throw new \InvalidArgumentException( 'Недопустимый режим импорта.' );
		}

		$catalog = $this->catalog();

		if ( 'merge' === $mode ) {

			$candidate = [];

			foreach ( $sanitized_fields as $field_id => $value ) {

				$id = (string) $field_id;

				if ( $catalog->is_transferable( $id ) ) {

					$candidate[ $id ] = $value;
				}
			}

			return $candidate;
		}

		$candidate = [];

		foreach ( $catalog->transferable() as $field_id => $field ) {

			$id = (string) $field_id;

			if ( array_key_exists( $id, $sanitized_fields ) ) {

				$candidate[ $id ] = $sanitized_fields[ $id ];

				continue;
			}

			$candidate[ $id ] = $field->sanitize( $field->get_default() );
		}

		return $candidate;
	}


	/**
	 * Строит diff «было → станет» для кандидата (только переносимые поля).
	 *
	 * @param array $candidate Значения кандидата id → значение.
	 *
	 * @return list<array{id:string, label:string, old:mixed, new:mixed, changed:bool}>
	 */
	public function build_diff( array $candidate ): array {

		$catalog = $this->catalog();
		$current = $this->manager->get_repository()->get();
		$diff    = [];

		foreach ( $candidate as $field_id => $new_value ) {

			$id    = (string) $field_id;
			$field = $catalog->get( $id );

			if ( null === $field ) {

				continue;
			}

			$old = array_key_exists( $id, $current ) ? $current[ $id ] : $field->get_default();

			$diff[] = [
				'id'      => $id,
				'label'   => $field->get_label(),
				'old'     => $old,
				'new'     => $new_value,
				'changed' => $old !== $new_value,
			];
		}

		return $diff;
	}


	/**
	 * Предпросмотр импорта: валидация, расчёт кандидата и diff, сохранение
	 * кандидата в transient. Опция в БД не пишется.
	 *
	 * @param array<string, mixed> $envelope Конверт Transfer.
	 *
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, warnings?:list<string>, preview_id?:string, diff?:list<array<string, mixed>>, mode?:string, ignored?:array<string, string>}
	 */
	public function preview( array $envelope, string $mode, int $user_id ): array {

		$option_key = $this->manager->get_option_key();
		$plugin     = $this->manager->get_plugin_slug();
		$catalog    = $this->catalog();

		$validation = $this->validator->validate_envelope( $envelope, $option_key, $plugin, $catalog );

		if ( ! $validation['ok'] ) {

			return [
				'ok'         => false,
				'error_code' => $validation['error_code'],
				'errors'     => $validation['errors'],
				'warnings'   => $validation['warnings'],
			];
		}

		try {

			$candidate = $this->compute_candidate( $validation['fields'], $mode );
		} catch ( \InvalidArgumentException $e ) {

			return [
				'ok'         => false,
				'error_code' => 'invalid_mode',
				'errors'     => [ 'Недопустимый режим импорта.' ],
				'warnings'   => $validation['warnings'],
			];
		}

		$diff = $this->build_diff( $candidate );

		$preview_id = $this->store->save(
			$user_id,
			$option_key,
			$plugin,
			$mode,
			$candidate,
			$validation['warnings']
		);

		$this->logger->debug( 'preview: diff рассчитан', [
			'preview_id'     => $preview_id,
			'option_key'     => $option_key,
			'plugin'         => $plugin,
			'mode'           => $mode,
			'fields_count'   => count( $candidate ),
			'changed_count'  => count( array_filter( $diff, static fn( array $row ): bool => true === $row['changed'] ) ),
			'warnings_count' => count( $validation['warnings'] ),
			'field_ids'      => array_values( array_map( 'strval', array_keys( $candidate ) ) ),
		] );

		return [
			'ok'         => true,
			'preview_id' => $preview_id,
			'diff'       => $diff,
			'warnings'   => $validation['warnings'],
			'mode'       => $mode,
			'ignored'    => $validation['ignored'],
		];
	}


	/**
	 * Применение подтверждённого предпросмотра.
	 *
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, mode?:string, updated_fields?:list<string>, backup_created?:bool}
	 */
	public function apply( string $preview_id, int $user_id, string $option_key ): array {

		$own_option_key = $this->manager->get_option_key();

		if ( $option_key !== $own_option_key ) {

			$this->logger->warning( 'apply: option_key не совпадает с менеджером', [
				'option_key' => $own_option_key,
				'reason'     => 'option_mismatch',
			] );

			return [
				'ok'         => false,
				'error_code' => 'target',
				'errors'     => [ 'Предпросмотр относится к другой опции.' ],
			];
		}

		$payload = $this->store->get( $preview_id, $user_id, $option_key );

		if ( null === $payload ) {

			return [
				'ok'         => false,
				'error_code' => 'expired',
				'errors'     => [ 'Предпросмотр истёк или не найден. Повторите импорт файла.' ],
			];
		}

		$mode = (string) $payload['mode'];
		$catalog = $this->catalog();
		$candidate = [];

		foreach ( $payload['candidate'] as $field_id => $value ) {

			$id = (string) $field_id;

			if ( ! $catalog->is_transferable( $id ) ) {

				continue;
			}

			$candidate[ $id ] = $value;
		}

		$current = $this->manager->get_repository()->get();
		$new     = $current;

		foreach ( $candidate as $field_id => $value ) {

			$new[ $field_id ] = $value;
		}

		$backup_created = false;

		if ( 'replace' === $mode ) {

			$backup_key = TransferSchema::backup_option_key( $own_option_key );
			$backup     = [
				'option'         => $current,
				'created_at'     => time(),
				'user_id'        => $user_id,
				'mode'           => 'replace',
				'plugin_version' => (string) ( $this->manager->get_config()['plugin_version'] ?? '' ),
			];

			$backup_saved = update_option( $backup_key, $backup, false );

			if ( false === $backup_saved ) {

				$this->logger->error( 'apply: не удалось сохранить бэкап перед replace', [
					'option_key' => $own_option_key,
					'preview_id' => $preview_id,
				] );

				return [
					'ok'         => false,
					'error_code' => 'backup_failed',
					'errors'     => [ 'Не удалось сохранить резервную копию настроек.' ],
				];
			}

			$backup_created = true;
		}

		$updated = $this->manager->get_repository()->update( $new );

		if ( ! $updated ) {

			$this->logger->error( 'apply: не удалось записать настройки', [
				'option_key' => $own_option_key,
				'preview_id' => $preview_id,
				'mode'       => $mode,
			] );

			return [
				'ok'             => false,
				'error_code'     => 'update_failed',
				'errors'         => [ 'Не удалось сохранить настройки.' ],
				'backup_created' => $backup_created,
			];
		}

		$this->manager->get_repository()->clear_cache();
		$this->store->delete( $preview_id );

		$this->logger->info( 'apply: импорт применён', [
			'option_key'     => $own_option_key,
			'preview_id'     => $preview_id,
			'mode'           => $mode,
			'user_id'        => $user_id,
			'updated_fields' => array_values( array_map( 'strval', array_keys( $candidate ) ) ),
			'fields_count'   => count( $candidate ),
			'backup_created' => $backup_created,
		] );

		return [
			'ok'             => true,
			'mode'           => $mode,
			'updated_fields' => array_values( array_map( 'strval', array_keys( $candidate ) ) ),
			'backup_created' => $backup_created,
		];
	}


	/**
	 * Метаданные слота бэкапа (без значения опции) или null.
	 *
	 * @return array{created_at:int, user_id:int, mode:string, plugin_version:string}|null
	 */
	public function backup_info( string $option_key ): ?array {

		$backup = get_option( TransferSchema::backup_option_key( $option_key ), null );

		if ( ! is_array( $backup ) || ! is_array( $backup['option'] ?? null ) ) {

			return null;
		}

		return [
			'created_at'     => (int) ( $backup['created_at'] ?? 0 ),
			'user_id'        => (int) ( $backup['user_id'] ?? 0 ),
			'mode'           => (string) ( $backup['mode'] ?? 'replace' ),
			'plugin_version' => (string) ( $backup['plugin_version'] ?? '' ),
		];
	}


	/**
	 * Откат последнего replace: восстановление снимка опции и удаление слота.
	 *
	 * @return array{ok:bool, error_code?:string, errors?:list<string>, restored_at?:int}
	 */
	public function rollback( int $user_id, string $option_key ): array {

		$own_option_key = $this->manager->get_option_key();

		if ( $option_key !== $own_option_key ) {

			return [
				'ok'         => false,
				'error_code' => 'target',
				'errors'     => [ 'Откат относится к другой опции.' ],
			];
		}

		$backup_key = TransferSchema::backup_option_key( $own_option_key );
		$backup     = get_option( $backup_key, null );

		if ( ! is_array( $backup ) || ! is_array( $backup['option'] ?? null ) ) {

			$this->logger->warning( 'rollback: бэкап отсутствует', [
				'option_key' => $own_option_key,
				'user_id'    => $user_id,
			] );

			return [
				'ok'         => false,
				'error_code' => 'no_backup',
				'errors'     => [ 'Резервная копия не найдена.' ],
			];
		}

		$restored = $this->manager->get_repository()->update( $backup['option'] );

		if ( ! $restored ) {

			$this->logger->error( 'rollback: не удалось восстановить настройки', [
				'option_key' => $own_option_key,
				'user_id'    => $user_id,
			] );

			return [
				'ok'         => false,
				'error_code' => 'update_failed',
				'errors'     => [ 'Не удалось восстановить настройки из резервной копии.' ],
			];
		}

		$this->manager->get_repository()->clear_cache();
		delete_option( $backup_key );

		$restored_at = time();

		$this->logger->info( 'rollback: настройки восстановлены из бэкапа', [
			'option_key'        => $own_option_key,
			'user_id'           => $user_id,
			'backup_created_at' => (int) ( $backup['created_at'] ?? 0 ),
			'fields_count'      => count( $backup['option'] ),
		] );

		return [
			'ok'          => true,
			'restored_at' => $restored_at,
		];
	}
}
