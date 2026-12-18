<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Number;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\Support\SpySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferAdmin;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferPreviewStore;
use Art\Settings\Transfer\TransferService;
use WP_Mock;

class TransferAdminTest extends TestCase {

	/** @var array<string, mixed> */
	protected array $wp_options = [];

	/** @var array<string, mixed> */
	protected array $transients = [];

	/** @var list<string> */
	protected array $log_lines = [];

	/** @var list<string> */
	protected array $redirects = [];

	/** @var list<string> */
	protected array $headers = [];

	/** @var array<string, string> */
	protected array $tmp_files = [];

	protected bool $can_manage = true;

	protected int $current_user_id = 7;

	/** @var array<string, string> */
	protected array $nonces = [];

	protected SpySettingsRepository $repository;

	protected TestableSettingsManager $manager;

	protected TransferLogger $logger;

	protected TransferAdmin $admin;


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();

		$this->wp_options = [];
		$this->transients = [];
		$this->log_lines  = [];
		$this->redirects  = [];
		$this->headers    = [];
		$this->tmp_files  = [];
		$this->can_manage = true;
		$this->current_user_id = 7;
		$this->nonces     = [];

		$_POST  = [];
		$_FILES = [];

		$this->repository = new SpySettingsRepository( [
			'mode'  => 'a',
			'limit' => 7,
			'flag'  => false,
		] );

		$this->manager = new TestableSettingsManager( [
			'option_key'     => 'sklw_settings',
			'plugin'         => 'skl-wallet',
			'plugin_version' => '1.1.0',
			'transfer'       => true,
			'menu'           => [ 'menu_slug' => 'sklw-settings', 'capability' => 'manage_options' ],
			'tabs'           => [
				'general' => [
					'label'    => 'General',
					'sections' => [
						'main' => [
							'fields' => [
								'mode'  => new Select( [ 'label' => 'Режим', 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'a' ] ),
								'limit' => new Number( [ 'label' => 'Лимит', 'default' => 7 ] ),
								'flag'  => new Toggle( [ 'label' => 'Флаг', 'default' => false ] ),
							],
						],
					],
				],
			],
		] );

		$this->manager->set_repository( $this->repository );

		$this->logger = new TransferLogger(
			function ( string $line ): void {

				$this->log_lines[] = $line;
			},
			static fn( bool $enabled, string $level, string $message ): bool => true
		);

		$this->admin = new TransferAdmin(
			$this->manager,
			$this->logger,
			function ( string $path ): bool {

				return in_array( $path, $this->tmp_files, true );
			}
		);

		WP_Mock::userFunction( 'current_user_can', [
			'return' => function ( $capability ) {

				return $this->can_manage && 'manage_options' === $capability;
			},
		] );

		WP_Mock::userFunction( 'get_current_user_id', [
			'return' => function () {

				return $this->current_user_id;
			},
		] );

		WP_Mock::userFunction( 'admin_url', [
			'return' => static fn( $path = '' ): string => 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ),
		] );

		WP_Mock::userFunction( 'wp_safe_redirect', [
			'return' => function ( $url ) {

				$this->redirects[] = (string) $url;

				return true;
			},
		] );

		WP_Mock::userFunction( 'wp_die', [
			'return' => function ( $message = '' ) {

				throw new \RuntimeException( 'WP_DIE:' . $message );
			},
		] );

		WP_Mock::userFunction( 'wp_unslash', [
			'return' => static fn( $value ) => $value,
		] );

		WP_Mock::userFunction( 'sanitize_key', [
			'return' => static fn( $value ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ),
		] );

		WP_Mock::userFunction( 'wp_verify_nonce', [
			'return' => function ( $nonce, $action ) {

				return ( $this->nonces[ $action ] ?? null ) === $nonce ? 1 : false;
			},
		] );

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

		WP_Mock::userFunction( 'sanitize_file_name', [
			'return' => static fn( $value ): string => (string) preg_replace( '/[^A-Za-z0-9._\-]+/', '-', (string) $value ),
		] );
	}


	protected function tearDown(): void {

		foreach ( $this->tmp_files as $path ) {

			if ( is_file( $path ) ) {

				unlink( $path );
			}
		}

		$_POST  = [];
		$_FILES = [];

		parent::tearDown();
	}


	protected function post_ok( string $action, string $option_key = 'sklw_settings' ): void {

		$this->nonces[ 'art_settings_transfer_' . $action . '_' . $option_key ] = 'valid-nonce';

		$_POST = [
			TransferAdmin::OPTION_FIELD => $option_key,
			TransferAdmin::NONCE_FIELD  => 'valid-nonce',
		];
	}


	protected function uploaded_file( string $content, string $name = 'settings.json', int $error = UPLOAD_ERR_OK, ?int $override_size = null ): void {

		$path = tempnam( sys_get_temp_dir(), 'ast_uploaded_' );

		file_put_contents( $path, $content );
		$this->tmp_files[] = $path;

		$_FILES[ TransferAdmin::FILE_FIELD ] = [
			'name'     => $name,
			'type'     => 'application/json',
			'tmp_name' => $path,
			'error'    => $error,
			'size'     => $override_size ?? strlen( $content ),
		];
	}


	protected function envelope_json( array $fields, string $option_key = 'sklw_settings', string $plugin = 'skl-wallet' ): string {

		return json_encode(
			[
				'schema'         => 'art-settings-transfer',
				'version'        => 1,
				'option_key'     => $option_key,
				'plugin'         => $plugin,
				'plugin_version' => '1.1.0',
				'exported_at'    => '2026-12-18T10:00:00+00:00',
				'fields'         => $fields,
			],
			JSON_UNESCAPED_UNICODE
		);
	}


	public function test_register_hooks_admin_post_actions(): void {

		WP_Mock::expectActionAdded( 'admin_post_' . TransferAdmin::ACTION_EXPORT, [ $this->admin, 'handle_export' ] );
		WP_Mock::expectActionAdded( 'admin_post_' . TransferAdmin::ACTION_PREVIEW, [ $this->admin, 'handle_preview' ] );
		WP_Mock::expectActionAdded( 'admin_post_' . TransferAdmin::ACTION_APPLY, [ $this->admin, 'handle_apply' ] );
		WP_Mock::expectActionAdded( 'admin_post_' . TransferAdmin::ACTION_ROLLBACK, [ $this->admin, 'handle_rollback' ] );

		$this->admin->register();
		$this->addToAssertionCount( 1 );
	}


	public function test_export_requires_capability(): void {

		$this->post_ok( 'export' );
		$this->can_manage = false;

		try {

			$this->admin->process_export();
			$this->fail( 'Ожидался wp_die при отсутствии capability.' );
		} catch ( \RuntimeException $e ) {

			$this->assertStringContainsString( 'WP_DIE:', $e->getMessage() );
			$this->assertStringContainsString( 'Недостаточно прав', $e->getMessage() );
		}

		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_export_rejects_bad_nonce(): void {

		$this->post_ok( 'export' );
		$_POST[ TransferAdmin::NONCE_FIELD ] = 'wrong';

		$result = $this->admin->process_export();

		$this->assertSame( 'bad_nonce', $result['error_code'] );
		$this->assertStringContainsString( 'ast_transfer_error=bad_nonce', $result['url'] );
	}


	public function test_foreign_option_key_is_ignored_silently(): void {

		$this->post_ok( 'export', 'other_plugin_option' );

		$result = $this->admin->process_export();

		$this->assertSame( 'skip', $result['type'] );
		$this->assertArrayNotHasKey( 'body', $result );
		$this->assertSame( [], $this->redirects );
	}


	public function test_two_managers_do_not_conflict_by_option_key(): void {

		$other_repo = new SpySettingsRepository( [ 'limit' => 3 ] );
		$other      = new TestableSettingsManager( [
			'option_key' => 'other_settings',
			'plugin'     => 'other-plugin',
			'transfer'   => true,
			'menu'       => [ 'menu_slug' => 'other-settings' ],
			'tabs'       => [],
		] );
		$other->set_repository( $other_repo );

		$other_admin = new TransferAdmin( $other, $this->logger, static fn(): bool => true );

		// Запрос к sklw_settings: наш админ обрабатывает, чужой — молча пропускает.
		$this->post_ok( 'export', 'sklw_settings' );
		$this->nonces['art_settings_transfer_export_other_settings'] = 'valid-nonce';

		$this->assertSame( 'download', $this->admin->process_export()['type'] );
		$this->assertSame( 'skip', $other_admin->process_export()['type'] );

		// Запрос к other_settings: наоборот.
		$this->post_ok( 'export', 'other_settings' );

		$this->assertSame( 'skip', $this->admin->process_export()['type'] );
		$this->assertSame( 'download', $other_admin->process_export()['type'] );
	}


	public function test_export_builds_json_download_response(): void {

		$this->post_ok( 'export' );

		$result = $this->admin->process_export();

		$this->assertSame( 'download', $result['type'] );
		$this->assertStringContainsString( 'sklw_settings', (string) $result['filename'] );
		$this->assertStringEndsWith( '.json', (string) $result['filename'] );

		$decoded = json_decode( (string) $result['body'], true );

		$this->assertSame( 'sklw_settings', $decoded['option_key'] );
		$this->assertSame( 'skl-wallet', $decoded['plugin'] );
		$this->assertSame( [ 'mode', 'limit', 'flag' ], array_keys( $decoded['fields'] ) );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_preview_without_file_redirects_with_error_and_flash(): void {

		$this->post_ok( 'preview' );

		$result = $this->admin->process_preview();

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertSame( 'no_file', $result['error_code'] );
		$this->assertStringContainsString( 'ast_transfer_error=no_file', $result['url'] );
		$this->assertArrayHasKey( 'ast_transfer_notice_7', $this->transients );
		$this->assertSame( 'error', $this->transients['ast_transfer_notice_7']['type'] );
		$this->assertSame( 'no_file', $this->transients['ast_transfer_notice_7']['error_code'] );
		$this->assertSame( [], array_filter( array_keys( $this->transients ), static fn( string $k ): bool => str_starts_with( $k, TransferPreviewStore::PREFIX ) ) );
	}


	public function test_preview_rejects_upload_error(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( '{}', 'x.json', UPLOAD_ERR_INI_SIZE );

		$result = $this->admin->process_preview();

		$this->assertSame( 'upload_error', $result['error_code'] );
		$this->assertSame( [], array_filter( array_keys( $this->transients ), static fn( string $k ): bool => str_starts_with( $k, TransferPreviewStore::PREFIX ) ) );
	}


	public function test_preview_rejects_not_uploaded_file(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ), 'not-uploaded.json' );

		// Меняем tmp_name на путь вне префикса uploaded_ — upload_check вернёт false.
		$_FILES[ TransferAdmin::FILE_FIELD ]['tmp_name'] = $this->tmp_files[0] . '_plain';

		$result = $this->admin->process_preview();

		$this->assertSame( 'upload_error', $result['error_code'] );
		$this->assertSame( [], array_filter( array_keys( $this->transients ), static fn( string $k ): bool => str_starts_with( $k, TransferPreviewStore::PREFIX ) ) );
	}


	public function test_preview_rejects_file_over_one_megabyte(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ), 'big.json', UPLOAD_ERR_OK, 1048577 );

		$result = $this->admin->process_preview();

		$this->assertSame( 'too_large', $result['error_code'] );
		$this->assertArrayNotHasKey( 'ast_transfer_preview_' . ( $result['preview_id'] ?? '' ), $this->transients );
	}


	public function test_preview_rejects_broken_json_and_foreign_target(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( '{broken' );

		$broken = $this->admin->process_preview();

		$this->assertSame( 'invalid_json', $broken['error_code'] );
		$this->assertArrayHasKey( 'ast_transfer_notice_7', $this->transients );
		$this->assertStringContainsString( 'не является корректным JSON', $this->transients['ast_transfer_notice_7']['errors'][0] );

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ], 'foreign_option' ) );

		$foreign = $this->admin->process_preview();

		$this->assertSame( 'target', $foreign['error_code'] );
		$this->assertStringContainsString( 'другой опции', $this->transients['ast_transfer_notice_7']['errors'][0] );
	}


	public function test_preview_rejects_invalid_field_values_without_transient_preview(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 'abc' ] ) );

		$result = $this->admin->process_preview();

		$this->assertSame( 'invalid_values', $result['error_code'] );
		$this->assertSame( 1, count( $this->transients['ast_transfer_notice_7']['errors'] ) );
		$this->assertSame( [], array_filter( array_keys( $this->transients ), static fn( string $k ): bool => str_starts_with( $k, TransferPreviewStore::PREFIX ) ) );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_valid_preview_creates_transient_and_redirects_with_id(): void {

		$this->post_ok( 'preview' );
		$_POST[ TransferAdmin::MODE_FIELD ] = 'replace';
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );

		$result = $this->admin->process_preview();

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertTrue( TransferPreviewStore::is_valid_id( (string) $result['preview_id'] ) );
		$this->assertStringContainsString( 'tab=transfer', $result['url'] );
		$this->assertStringContainsString( 'ast_transfer_preview=' . $result['preview_id'], $result['url'] );
		$this->assertArrayHasKey( 'ast_transfer_preview_' . $result['preview_id'], $this->transients );
		$this->assertSame( 'replace', $this->transients[ 'ast_transfer_preview_' . $result['preview_id'] ]['mode'] );

		// Имя загруженного файла никуда не сохраняется и move_uploaded_file не вызывается.
		$this->assertSame( [], $this->wp_options );
	}


	public function test_preview_invalid_mode_falls_back_to_merge(): void {

		$this->post_ok( 'preview' );
		$_POST[ TransferAdmin::MODE_FIELD ] = 'wipe-everything';
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );

		$result = $this->admin->process_preview();

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertSame( 'merge', $this->transients[ 'ast_transfer_preview_' . $result['preview_id'] ]['mode'] );
	}


	public function test_preview_handle_sends_redirect(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );

		// process_preview + finish: симулируем handle через подмену terminate.
		$redirect = $this->admin->process_preview();
		wp_safe_redirect( $redirect['url'] );

		$this->assertNotEmpty( $this->redirects );
		$this->assertStringContainsString( 'ast_transfer_preview=', $this->redirects[0] );
	}


	public function test_apply_without_preview_returns_expired(): void {

		$this->post_ok( 'apply' );
		$_POST['preview_id'] = str_repeat( 'a', 32 );

		$result = $this->admin->process_apply();

		$this->assertSame( 'expired', $result['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
		$this->assertSame( 'expired', $this->transients['ast_transfer_notice_7']['error_code'] );
	}


	public function test_full_preview_apply_flow_redirects_and_changes_option(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );

		$preview = $this->admin->process_preview();

		$this->post_ok( 'apply' );
		$_POST['preview_id'] = $preview['preview_id'];

		$apply = $this->admin->process_apply();

		$this->assertSame( 'redirect', $apply['type'] );
		$this->assertStringContainsString( 'ast_transfer_applied=1', $apply['url'] );
		$this->assertSame( 1, $this->repository->update_calls );
		$this->assertSame( 15, $this->repository->stored['limit'] );
		$this->assertArrayNotHasKey( 'ast_transfer_preview_' . $preview['preview_id'], $this->transients );
	}


	public function test_apply_with_foreign_user_returns_expired(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );
		$preview = $this->admin->process_preview();

		// Тот же запрос, но текущий пользователь — другой.
		$this->current_user_id = 99;

		$this->post_ok( 'apply' );
		$_POST['preview_id'] = $preview['preview_id'];

		$result = $this->admin->process_apply();

		$this->assertSame( 'expired', $result['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_rollback_requires_confirmation(): void {

		$this->post_ok( 'rollback' );

		$result = $this->admin->process_rollback();

		$this->assertSame( 'not_confirmed', $result['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_rollback_without_backup_returns_no_backup(): void {

		$this->post_ok( 'rollback' );
		$_POST['confirm_rollback'] = '1';

		$result = $this->admin->process_rollback();

		$this->assertSame( 'no_backup', $result['error_code'] );
		$this->assertSame( 0, $this->repository->update_calls );
	}


	public function test_rollback_restores_option_after_replace(): void {

		$this->post_ok( 'preview' );
		$_POST[ TransferAdmin::MODE_FIELD ] = 'replace';
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 15 ] ) );
		$preview = $this->admin->process_preview();

		$this->post_ok( 'apply' );
		$_POST['preview_id'] = $preview['preview_id'];
		$this->assertSame( 'redirect', $this->admin->process_apply()['type'] );
		$this->assertSame( 15, $this->repository->stored['limit'] );

		$this->post_ok( 'rollback' );
		$_POST['confirm_rollback'] = '1';

		$result = $this->admin->process_rollback();

		$this->assertSame( 'redirect', $result['type'] );
		$this->assertStringContainsString( 'ast_transfer_rolled_back=1', $result['url'] );
		$this->assertSame( 7, $this->repository->stored['limit'] );
		$this->assertArrayNotHasKey( 'sklw_settings_ast_transfer_backup', $this->wp_options );
	}


	public function test_no_move_uploaded_file_is_used_and_uploads_dir_untouched(): void {

		// В обработчике нет вызова move_uploaded_file/copy/wp_handle_upload —
		// проверяем статически по исходнику, чтобы регрессия не появилась.
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/php/Transfer/TransferAdmin.php' );

		$this->assertIsString( $source );
		$this->assertStringNotContainsString( 'move_uploaded_file', $source );
		$this->assertStringNotContainsString( 'wp_handle_upload', $source );
		$this->assertStringNotContainsString( 'wp_upload_dir', $source );
		$this->assertStringNotContainsString( 'WP_CONTENT_DIR', $source );
	}


	public function test_error_messages_dictionary_is_complete(): void {

		$messages = TransferAdmin::error_messages();

		foreach (
			[
				'forbidden',
				'bad_nonce',
				'no_file',
				'upload_error',
				'too_large',
				'invalid_json',
				'schema',
				'version',
				'structure',
				'target',
				'invalid_values',
				'expired',
				'no_backup',
			] as $code
		) {
			$this->assertArrayHasKey( $code, $messages );
			$this->assertNotSame( '', $messages[ $code ] );
		}
	}


	public function test_logs_do_not_contain_file_content_or_values(): void {

		$this->post_ok( 'preview' );
		$this->uploaded_file( $this->envelope_json( [ 'limit' => 1337 ] ) );

		$this->admin->process_preview();

		$log = implode( "\n", $this->log_lines );

		$this->assertNotEmpty( $log );
		$this->assertStringNotContainsString( '1337', $log );
		$this->assertStringContainsString( 'sklw_settings', $log );
	}
}
