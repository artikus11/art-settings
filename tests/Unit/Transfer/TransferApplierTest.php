<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Button;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\Support\SpySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferApplier;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferPreviewStore;
use Art\Settings\Transfer\TransferSchema;
use WP_Mock;

class TransferApplierTest extends TestCase {

	/** @var array<string, mixed> */
	protected array $wp_options = [];

	/** @var list<array{0:string, 1:mixed, 2:mixed}> */
	protected array $update_option_calls = [];

	/** @var array<string, mixed> */
	protected array $transients = [];

	/** @var list<string> */
	protected array $log_lines = [];

	protected SpySettingsRepository $repository;

	protected TestableSettingsManager $manager;

	protected TransferLogger $logger;

	protected TransferPreviewStore $store;

	protected TransferApplier $applier;


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();

		$this->wp_options          = [];
		$this->update_option_calls = [];
		$this->transients          = [];
		$this->log_lines           = [];

		$this->repository = new SpySettingsRepository( $this->base_option() );
		$this->manager    = $this->make_manager( $this->repository );
		$this->logger     = new TransferLogger(
			function ( string $line ): void {

				$this->log_lines[] = $line;
			},
			static fn( bool $enabled, string $level, string $message ): bool => true
		);
		$this->store   = new TransferPreviewStore( $this->logger );
		$this->applier = new TransferApplier( $this->manager, $this->store, $this->logger );

		WP_Mock::userFunction( 'get_option', [
			'return' => function ( $key, $default = false ) {

				return array_key_exists( $key, $this->wp_options ) ? $this->wp_options[ $key ] : $default;
			},
		] );

		WP_Mock::userFunction( 'update_option', [
			'return' => function ( $key, $value, $autoload = null ) {

				$this->update_option_calls[] = [ (string) $key, $value, $autoload ];
				$this->wp_options[ $key ]    = $value;

				return true;
			},
		] );

		WP_Mock::userFunction( 'delete_option', [
			'return' => function ( $key ) {

				unset( $this->wp_options[ $key ] );

				return true;
			},
		] );

		WP_Mock::userFunction( 'set_transient', [
			'return' => function ( $key, $value, $ttl = 0 ) {

				$this->transients[ $key ] = $value;

				return true;
			},
		] );

		WP_Mock::userFunction( 'get_transient', [
			'return' => function ( $key ) {

				return $this->transients[ $key ] ?? false;
			},
		] );

		WP_Mock::userFunction( 'delete_transient', [
			'return' => function ( $key ) {

				unset( $this->transients[ $key ] );

				return true;
			},
		] );
	}


	protected function base_option(): array {

		return [
			'mode'           => 'a',
			'flag'           => false,
			'limit'          => 7,
			'items'          => [ [ 'name' => 'one', 'count' => 1 ] ],
			'secret_field'   => 'option-secret',
			'excluded_field' => 'option-excluded',
			'foreign_key'    => 'option-foreign',
			'action'         => 'option-button',
		];
	}


	protected function make_manager( SpySettingsRepository $repository ): TestableSettingsManager {

		$manager = new TestableSettingsManager( [
			'option_key'       => 'sklw_settings',
			'plugin'           => 'skl-wallet',
			'plugin_version'   => '1.1.0',
			'transfer'         => true,
			'transfer_exclude' => [ 'excluded_field' ],
			'menu'             => [ 'menu_slug' => 'sklw-settings' ],
			'tabs'             => [
				'general' => [
					'label'    => 'General',
					'sections' => [
						'main' => [
							'fields' => [
								'mode'           => new Select( [ 'label' => 'Режим', 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'a' ] ),
								'flag'           => new Toggle( [ 'label' => 'Флаг', 'default' => false ] ),
								'limit'          => new Number( [ 'label' => 'Лимит', 'default' => 7 ] ),
								'items'          => new Repeater( [
									'label'    => 'Строки',
									'default'  => [ [ 'name' => 'default', 'count' => 0 ] ],
									'fields'   => [
										'name'  => new Text( [ 'default' => 'default' ] ),
										'count' => new Number( [ 'default' => 0 ] ),
									],
								] ),
								'secret_field'   => new Text( [ 'label' => 'Секрет', 'sensitive' => true, 'default' => 'secret-default' ] ),
								'excluded_field' => new Text( [ 'label' => 'Исключённое', 'default' => 'excluded-default' ] ),
								'action'         => new Button( [ 'action' => 'do' ] ),
							],
						],
					],
				],
			],
		] );

		$manager->set_repository( $repository );

		return $manager;
	}


	protected function envelope( array $fields, string $option_key = 'sklw_settings', string $plugin = 'skl-wallet' ): array {

		return TransferSchema::build_envelope( $option_key, $plugin, '1.1.0', $fields );
	}


	public function test_compute_candidate_merge_only_included_fields(): void {

		$candidate = $this->applier->compute_candidate( [ 'limit' => 15, 'mode' => 'b' ], 'merge' );

		$this->assertSame( [ 'limit' => 15, 'mode' => 'b' ], $candidate );
	}


	public function test_compute_candidate_replace_adds_sanitized_defaults_for_missing(): void {

		$candidate = $this->applier->compute_candidate( [ 'limit' => 15 ], 'replace' );

		$this->assertSame( [ 'mode', 'flag', 'limit', 'items' ], array_keys( $candidate ) );
		$this->assertSame( 'a', $candidate['mode'] );
		$this->assertFalse( $candidate['flag'] );
		$this->assertSame( 15, $candidate['limit'] );
		$this->assertSame( [], $candidate['items'] );
		$this->assertArrayNotHasKey( 'secret_field', $candidate );
		$this->assertArrayNotHasKey( 'excluded_field', $candidate );
	}


	public function test_compute_candidate_drops_non_transferable_keys(): void {

		$candidate = $this->applier->compute_candidate(
			[
				'limit'        => 15,
				'secret_field' => 'hacked',
				'unknown'      => 'value',
			],
			'merge'
		);

		$this->assertSame( [ 'limit' => 15 ], $candidate );
	}


	public function test_compute_candidate_rejects_invalid_mode(): void {

		$this->expectException( \InvalidArgumentException::class );

		$this->applier->compute_candidate( [], 'invalid' );
	}


	public function test_preview_returns_diff_and_stores_transient_without_writing_option(): void {

		$result = $this->applier->preview( $this->envelope( [ 'limit' => 15, 'mode' => 'b' ] ), 'merge', 7 );

		$this->assertTrue( $result['ok'] );
		$this->assertTrue( TransferPreviewStore::is_valid_id( $result['preview_id'] ) );
		$this->assertCount( 2, $result['diff'] );

		$by_id = [];

		foreach ( $result['diff'] as $row ) {

			$by_id[ $row['id'] ] = $row;
		}

		$this->assertSame( 7, $by_id['limit']['old'] );
		$this->assertSame( 15, $by_id['limit']['new'] );
		$this->assertTrue( $by_id['limit']['changed'] );
		$this->assertSame( 'a', $by_id['mode']['old'] );
		$this->assertSame( 'b', $by_id['mode']['new'] );
		$this->assertSame( 'Режим', $by_id['mode']['label'] );

		$this->assertNotEmpty( $this->transients );
		$this->assertArrayHasKey( 'ast_transfer_preview_' . $result['preview_id'], $this->transients );
		$this->assertSame( 0, $this->repository->update_calls );
		$this->assertSame( 0, $this->repository->reset_calls );
		$this->assertSame( [], $this->update_option_calls );
	}


	public function test_preview_dedupe_replace_includes_all_transferable_fields(): void {

		$result = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'replace', 7 );

		$this->assertTrue( $result['ok'] );

		$ids = array_column( $result['diff'], 'id' );

		$this->assertSame( [ 'mode', 'flag', 'limit', 'items' ], $ids );
		$this->assertSame( [ 'mode' => 'a', 'flag' => false, 'limit' => 15, 'items' => [] ], $this->transients[ 'ast_transfer_preview_' . $result['preview_id'] ]['candidate'] );
	}


	public function test_preview_with_invalid_value_returns_error_and_no_transient(): void {

		$result = $this->applier->preview( $this->envelope( [ 'limit' => 'not-a-number' ] ), 'merge', 7 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'invalid_values', $result['error_code'] );
		$this->assertSame( [], $this->transients );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_preview_with_target_mismatch_returns_error_and_no_transient(): void {

		$result = $this->applier->preview( $this->envelope( [ 'limit' => 15 ], 'other_option' ), 'merge', 7 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'target', $result['error_code'] );
		$this->assertSame( [], $this->transients );
	}


	public function test_preview_unknown_sensitive_excluded_are_warnings_and_not_in_diff(): void {

		$result = $this->applier->preview(
			$this->envelope( [
				'limit'          => 15,
				'foo'            => 'x',
				'secret_field'   => 'secret-from-file',
				'excluded_field' => 'excluded-from-file',
			] ),
			'merge',
			7
		);

		$this->assertTrue( $result['ok'] );
		$this->assertCount( 3, $result['warnings'] );
		$this->assertSame( [ 'limit' ], array_column( $result['diff'], 'id' ) );
		$this->assertSame(
			[
				'foo'            => 'unknown',
				'secret_field'   => 'sensitive',
				'excluded_field' => 'excluded',
			],
			$result['ignored']
		);

		$log = implode( "\n", $this->log_lines );
		$this->assertStringNotContainsString( 'secret-from-file', $log );
		$this->assertStringNotContainsString( 'excluded-from-file', $log );
	}


	public function test_apply_merge_updates_only_file_fields_preserving_foreign_keys(): void {

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'merge', 7 );
		$result  = $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'merge', $result['mode'] );
		$this->assertSame( [ 'limit' ], $result['updated_fields'] );
		$this->assertFalse( $result['backup_created'] );

		$this->assertSame( 1, $this->repository->update_calls );
		$this->assertSame( 1, $this->repository->clear_cache_calls );
		$this->assertSame( 0, $this->repository->reset_calls );

		$saved = $this->repository->updated_data[0];

		$this->assertSame( 15, $saved['limit'] );
		$this->assertSame( 'a', $saved['mode'] );
		$this->assertSame( [ [ 'name' => 'one', 'count' => 1 ] ], $saved['items'] );
		$this->assertSame( 'option-secret', $saved['secret_field'] );
		$this->assertSame( 'option-excluded', $saved['excluded_field'] );
		$this->assertSame( 'option-foreign', $saved['foreign_key'] );
		$this->assertArrayNotHasKey( 'sklw_settings_ast_transfer_backup', $this->wp_options );
		$this->assertSame( [], $this->transients );
	}


	public function test_apply_merge_does_not_touch_secrets_even_if_file_contains_them(): void {

		$preview = $this->applier->preview(
			$this->envelope( [
				'limit'          => 15,
				'secret_field'   => 'secret-from-file',
				'excluded_field' => 'excluded-from-file',
			] ),
			'merge',
			7
		);

		$result = $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( [ 'limit' ], $result['updated_fields'] );

		$saved = $this->repository->updated_data[0];

		$this->assertSame( 'option-secret', $saved['secret_field'] );
		$this->assertSame( 'option-excluded', $saved['excluded_field'] );
	}


	public function test_apply_replace_creates_backup_and_sanitizes_defaults(): void {

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'replace', 7 );
		$result  = $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'replace', $result['mode'] );
		$this->assertTrue( $result['backup_created'] );

		$backup_key = 'sklw_settings_ast_transfer_backup';
		$this->assertArrayHasKey( $backup_key, $this->wp_options );

		$backup = $this->wp_options[ $backup_key ];

		$this->assertSame( $this->base_option(), $backup['option'] );
		$this->assertSame( 7, $backup['user_id'] );
		$this->assertSame( 'replace', $backup['mode'] );
		$this->assertSame( '1.1.0', $backup['plugin_version'] );
		$this->assertIsInt( $backup['created_at'] );

		// Бэкап записан до update() опции.
		$this->assertSame( $backup_key, $this->update_option_calls[0][0] );
		$this->assertFalse( $this->update_option_calls[0][2] );

		$saved = $this->repository->updated_data[0];

		$this->assertSame( 15, $saved['limit'] );
		$this->assertSame( 'a', $saved['mode'] );
		$this->assertFalse( $saved['flag'] );
		$this->assertSame( [], $saved['items'] );
		$this->assertSame( 'option-secret', $saved['secret_field'] );
		$this->assertSame( 'option-excluded', $saved['excluded_field'] );
		$this->assertSame( 'option-foreign', $saved['foreign_key'] );
		$this->assertSame( 1, $this->repository->update_calls );
		$this->assertSame( 1, $this->repository->clear_cache_calls );
		$this->assertSame( 0, $this->repository->reset_calls );
	}


	public function test_repeated_replace_overwrites_backup_slot(): void {

		$first = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'replace', 7 );
		$this->applier->apply( $first['preview_id'], 7, 'sklw_settings' );

		$first_backup = $this->wp_options['sklw_settings_ast_transfer_backup'];

		$second = $this->applier->preview( $this->envelope( [ 'limit' => 25 ] ), 'replace', 8 );
		$this->applier->apply( $second['preview_id'], 8, 'sklw_settings' );

		$second_backup = $this->wp_options['sklw_settings_ast_transfer_backup'];

		$this->assertSame( 2, $this->repository->update_calls );
		$this->assertSame( 15, $second_backup['option']['limit'] );
		$this->assertSame( 8, $second_backup['user_id'] );
		$this->assertSame( $first_backup['option'], $this->base_option() );
	}


	public function test_apply_rejects_foreign_option_key_and_foreign_user(): void {

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'merge', 7 );

		$wrong_key = $this->applier->apply( $preview['preview_id'], 7, 'other_option' );

		$this->assertFalse( $wrong_key['ok'] );
		$this->assertSame( 'target', $wrong_key['error_code'] );

		$wrong_user = $this->applier->apply( $preview['preview_id'], 99, 'sklw_settings' );

		$this->assertFalse( $wrong_user['ok'] );
		$this->assertSame( 'expired', $wrong_user['error_code'] );

		$unknown = $this->applier->apply( str_repeat( 'b', 32 ), 7, 'sklw_settings' );

		$this->assertFalse( $unknown['ok'] );
		$this->assertSame( 'expired', $unknown['error_code'] );

		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_apply_cannot_be_replayed_after_success(): void {

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'merge', 7 );

		$this->assertTrue( $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' )['ok'] );

		$replay = $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertFalse( $replay['ok'] );
		$this->assertSame( 'expired', $replay['error_code'] );
	}


	public function test_apply_update_failure_reports_error_and_keeps_transient(): void {

		$this->repository->update_result = false;

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'merge', 7 );
		$result  = $this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'update_failed', $result['error_code'] );
		$this->assertArrayHasKey( 'ast_transfer_preview_' . $preview['preview_id'], $this->transients );
		$this->assertSame( 0, $this->repository->clear_cache_calls );

		$log = implode( "\n", $this->log_lines );
		$this->assertStringContainsString( 'apply: не удалось записать настройки', $log );
	}


	public function test_apply_ignores_candidate_keys_not_transferable_anymore(): void {

		// Кандидат сохранён до изменения конфигурации: secret/excluded ключи
		// в transient не должны попасть в опцию даже если конфиг изменился.
		$id = $this->store->save(
			7,
			'sklw_settings',
			'skl-wallet',
			'merge',
			[ 'limit' => 15, 'secret_field' => 'injected', 'excluded_field' => 'injected', 'random' => 'x' ]
		);

		$result = $this->applier->apply( $id, 7, 'sklw_settings' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( [ 'limit' ], $result['updated_fields'] );

		$saved = $this->repository->updated_data[0];

		$this->assertSame( 'option-secret', $saved['secret_field'] );
		$this->assertSame( 'option-excluded', $saved['excluded_field'] );
		$this->assertArrayNotHasKey( 'random', $saved );
	}


	public function test_backup_info_returns_metadata_without_option_value(): void {

		$this->assertNull( $this->applier->backup_info( 'sklw_settings' ) );

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'replace', 7 );
		$this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$info = $this->applier->backup_info( 'sklw_settings' );

		$this->assertIsArray( $info );
		$this->assertSame( 7, $info['user_id'] );
		$this->assertSame( 'replace', $info['mode'] );
		$this->assertSame( '1.1.0', $info['plugin_version'] );
		$this->assertGreaterThan( 0, $info['created_at'] );
		$this->assertArrayNotHasKey( 'option', $info );
	}


	public function test_rollback_restores_option_and_deletes_backup(): void {

		$preview = $this->applier->preview( $this->envelope( [ 'limit' => 15 ] ), 'replace', 7 );
		$this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );

		$this->assertSame( 15, $this->repository->get()['limit'] );

		$result = $this->applier->rollback( 7, 'sklw_settings' );

		$this->assertTrue( $result['ok'] );
		$this->assertIsInt( $result['restored_at'] );

		$restored = $this->repository->updated_data[1];

		$this->assertSame( $this->base_option(), $restored );
		$this->assertSame( 2, $this->repository->update_calls );
		$this->assertSame( 2, $this->repository->clear_cache_calls );
		$this->assertArrayNotHasKey( 'sklw_settings_ast_transfer_backup', $this->wp_options );
		// После clear_cache() get() возвращает данные «из БД» (SpySettingsRepository::$stored).
		$this->assertSame( 7, $this->repository->get()['limit'] );
	}


	public function test_rollback_without_backup_returns_error(): void {

		$result = $this->applier->rollback( 7, 'sklw_settings' );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'no_backup', $result['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
		$this->assertSame( 0, $this->repository->clear_cache_calls );
	}


	public function test_rollback_rejects_foreign_option_key(): void {

		$result = $this->applier->rollback( 7, 'other_option' );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'target', $result['error_code'] );
	}


	public function test_logs_do_not_contain_values_or_secrets(): void {

		$preview = $this->applier->preview(
			$this->envelope( [ 'limit' => 1337, 'items' => [ [ 'name' => 'log-secret-name', 'count' => 2 ] ] ] ),
			'replace',
			7
		);
		$this->applier->apply( $preview['preview_id'], 7, 'sklw_settings' );
		$this->applier->rollback( 7, 'sklw_settings' );

		$log = implode( "\n", $this->log_lines );

		$this->assertNotEmpty( $log );
		$this->assertStringNotContainsString( '1337', $log );
		$this->assertStringNotContainsString( 'log-secret-name', $log );
		$this->assertStringNotContainsString( 'option-secret', $log );
		$this->assertStringNotContainsString( 'secret-from-file', $log );
		$this->assertStringContainsString( 'sklw_settings', $log );
	}
}
