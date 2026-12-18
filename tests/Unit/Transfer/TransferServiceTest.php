<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Number;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\Support\SpySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferSchema;
use Art\Settings\Transfer\TransferService;
use WP_Mock;

class TransferServiceTest extends TestCase {

	/** @var array<string, mixed> */
	protected array $wp_options = [];

	/** @var array<string, mixed> */
	protected array $transients = [];

	/** @var list<string> */
	protected array $log_lines = [];

	protected SpySettingsRepository $repository;

	protected TestableSettingsManager $manager;

	protected TransferService $service;


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();

		$this->wp_options = [];
		$this->transients = [];
		$this->log_lines  = [];

		$this->repository = new SpySettingsRepository( [
			'mode'           => 'a',
			'limit'          => 7,
			'flag'           => false,
			'items'          => [ [ 'name' => 'one', 'count' => 1 ] ],
			'secret_field'   => 'option-secret',
			'foreign_key'    => 'option-foreign',
		] );

		$this->manager = new TestableSettingsManager( [
			'option_key'       => 'sklw_settings',
			'plugin'           => 'skl-wallet',
			'plugin_version'   => '1.1.0',
			'transfer'         => true,
			'transfer_exclude' => [],
			'menu'             => [ 'menu_slug' => 'sklw-settings' ],
			'tabs'             => [
				'general' => [
					'label'    => 'General',
					'sections' => [
						'main' => [
							'fields' => [
								'mode'         => new Select( [ 'label' => 'Режим', 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'a' ] ),
								'limit'        => new Number( [ 'label' => 'Лимит', 'default' => 7 ] ),
								'flag'         => new Toggle( [ 'label' => 'Флаг', 'default' => false ] ),
								'items'        => new Repeater( [
									'label'   => 'Строки',
									'default' => [],
									'fields'  => [
										'name'  => new Text( [ 'default' => '' ] ),
										'count' => new Number( [ 'default' => 0 ] ),
									],
								] ),
								'secret_field' => new Text( [ 'label' => 'Секрет', 'sensitive' => true, 'default' => '' ] ),
							],
						],
					],
				],
			],
		] );

		$this->manager->set_repository( $this->repository );

		$this->service = new TransferService(
			$this->manager,
			new TransferLogger(
				function ( string $line ): void {

					$this->log_lines[] = $line;
				},
				static fn( bool $enabled, string $level, string $message ): bool => true
			)
		);

		WP_Mock::userFunction( 'get_option', [
			'return' => function ( $key, $default = false ) {

				return array_key_exists( $key, $this->wp_options ) ? $this->wp_options[ $key ] : $default;
			},
		] );

		WP_Mock::userFunction( 'update_option', [
			'return' => function ( $key, $value, $autoload = null ) {

				$this->wp_options[ $key ] = $value;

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


	public function test_export_json_contains_only_transferable_fields(): void {

		$json     = $this->service->export_json();
		$envelope = json_decode( $json, true );

		$this->assertSame( TransferSchema::SCHEMA, $envelope['schema'] );
		$this->assertSame( 'sklw_settings', $envelope['option_key'] );
		$this->assertSame( 'skl-wallet', $envelope['plugin'] );
		$this->assertSame( '1.1.0', $envelope['plugin_version'] );
		$this->assertSame( [ 'mode', 'limit', 'flag', 'items' ], array_keys( $envelope['fields'] ) );
		$this->assertStringNotContainsString( 'secret_field', $json );
		$this->assertStringNotContainsString( 'foreign_key', $json );
		$this->assertStringNotContainsString( 'option-secret', $json );
	}


	public function test_suggested_filename_is_json(): void {

		WP_Mock::userFunction( 'sanitize_file_name', [
			'return' => static fn( $value ): string => (string) preg_replace( '/[^A-Za-z0-9._\-]+/', '-', (string) $value ),
		] );

		$filename = $this->service->suggested_filename();

		$this->assertStringEndsWith( '.json', $filename );
		$this->assertStringContainsString( 'sklw_settings', $filename );
	}


	public function test_merge_cycle_export_preview_apply(): void {

		$json   = $this->service->export_json();
		$data   = json_decode( $json, true );
		$data['fields'] = [ 'limit' => 42, 'mode' => 'b' ];
		$file_json = json_encode( $data, JSON_UNESCAPED_UNICODE );

		$preview = $this->service->preview_from_json( $file_json, 'merge', 7 );

		$this->assertTrue( $preview['ok'] );
		$this->assertCount( 2, $preview['diff'] );
		$this->assertSame( 0, $this->repository->update_calls );

		$apply = $this->service->apply( $preview['preview_id'], 7 );

		$this->assertTrue( $apply['ok'] );
		$this->assertSame( 'merge', $apply['mode'] );
		$this->assertSame( [ 'limit', 'mode' ], $apply['updated_fields'] );
		$this->assertFalse( $apply['backup_created'] );
		$this->assertSame( 1, $this->repository->update_calls );

		$saved = $this->repository->stored;

		$this->assertSame( 42, $saved['limit'] );
		$this->assertSame( 'b', $saved['mode'] );
		$this->assertSame( [ [ 'name' => 'one', 'count' => 1 ] ], $saved['items'] );
		$this->assertSame( 'option-secret', $saved['secret_field'] );
		$this->assertSame( 'option-foreign', $saved['foreign_key'] );
		$this->assertSame( [], $this->transients );
	}


	public function test_replace_cycle_creates_backup_and_rollback_restores(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 99 ];
		$file_json      = json_encode( $data, JSON_UNESCAPED_UNICODE );

		$preview = $this->service->preview_from_json( $file_json, 'replace', 7 );

		$this->assertTrue( $preview['ok'] );
		$this->assertSame( [ 'mode', 'limit', 'flag', 'items' ], array_column( $preview['diff'], 'id' ) );

		$apply = $this->service->apply( $preview['preview_id'], 7 );

		$this->assertTrue( $apply['ok'] );
		$this->assertSame( 'replace', $apply['mode'] );
		$this->assertTrue( $apply['backup_created'] );
		$this->assertSame( 99, $this->repository->stored['limit'] );
		$this->assertSame( 'a', $this->repository->stored['mode'] );
		$this->assertFalse( $this->repository->stored['flag'] );
		$this->assertSame( [], $this->repository->stored['items'] );
		$this->assertSame( 'option-secret', $this->repository->stored['secret_field'] );
		$this->assertSame( 'option-foreign', $this->repository->stored['foreign_key'] );

		$info = $this->service->backup_info();

		$this->assertIsArray( $info );
		$this->assertSame( 7, $info['user_id'] );

		$rollback = $this->service->rollback( 7 );

		$this->assertTrue( $rollback['ok'] );
		$this->assertSame( 7, $this->repository->stored['limit'] );
		$this->assertSame( 'a', $this->repository->stored['mode'] );
		$this->assertNull( $this->service->backup_info() );
	}


	public function test_empty_mode_defaults_to_merge(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 15 ];

		$preview = $this->service->preview_from_json( json_encode( $data ), '', 7 );

		$this->assertTrue( $preview['ok'] );
		$this->assertSame( 'merge', $preview['mode'] );
		$this->assertSame( [ 'limit' ], array_column( $preview['diff'], 'id' ) );
	}


	public function test_invalid_mode_is_rejected(): void {

		$preview = $this->service->preview_from_json( '{}', 'wipe', 7 );

		$this->assertFalse( $preview['ok'] );
		$this->assertSame( 'invalid_mode', $preview['error_code'] );
		$this->assertSame( [], $this->transients );
	}


	public function test_invalid_json_and_foreign_target_fail_without_transient(): void {

		$broken = $this->service->preview_from_json( '{not json', 'merge', 7 );

		$this->assertFalse( $broken['ok'] );
		$this->assertSame( 'invalid_json', $broken['error_code'] );

		$data                     = json_decode( $this->service->export_json(), true );
		$data['option_key']       = 'other_option';
		$data['fields']           = [ 'limit' => 15 ];
		$foreign                  = $this->service->preview_from_json( json_encode( $data ), 'merge', 7 );

		$this->assertFalse( $foreign['ok'] );
		$this->assertSame( 'target', $foreign['error_code'] );
		$this->assertSame( [], $this->transients );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_invalid_field_value_blocks_preview_without_transient(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 'abc' ];

		$preview = $this->service->preview_from_json( json_encode( $data ), 'merge', 7 );

		$this->assertFalse( $preview['ok'] );
		$this->assertSame( 'invalid_values', $preview['error_code'] );
		$this->assertSame( [], $this->transients );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_discard_preview_removes_transient(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 15 ];

		$preview = $this->service->preview_from_json( json_encode( $data ), 'merge', 7 );

		$this->assertArrayHasKey( 'ast_transfer_preview_' . $preview['preview_id'], $this->transients );

		$this->service->discard_preview( $preview['preview_id'] );

		$this->assertArrayNotHasKey( 'ast_transfer_preview_' . $preview['preview_id'], $this->transients );

		$apply = $this->service->apply( $preview['preview_id'], 7 );

		$this->assertFalse( $apply['ok'] );
		$this->assertSame( 'expired', $apply['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_apply_with_foreign_user_fails(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 15 ];

		$preview = $this->service->preview_from_json( json_encode( $data ), 'merge', 7 );
		$apply   = $this->service->apply( $preview['preview_id'], 99 );

		$this->assertFalse( $apply['ok'] );
		$this->assertSame( 'expired', $apply['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_max_file_size_constant(): void {

		$this->assertSame( 1048576, $this->service->max_file_size() );
		$this->assertSame( 1048576, TransferSchema::MAX_FILE_SIZE );
	}


	public function test_service_logs_never_contain_values(): void {

		$data           = json_decode( $this->service->export_json(), true );
		$data['fields'] = [ 'limit' => 1337 ];

		$preview = $this->service->preview_from_json( json_encode( $data ), 'merge', 7 );
		$this->service->apply( $preview['preview_id'], 7 );

		$log = implode( "\n", $this->log_lines );

		$this->assertNotEmpty( $log );
		$this->assertStringNotContainsString( '1337', $log );
		$this->assertStringNotContainsString( 'option-secret', $log );
		$this->assertStringContainsString( 'sklw_settings', $log );
	}
}
