<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Number;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Toggle;
use Art\Settings\Renderers\PageRenderer;
use Art\Settings\Tests\Support\SpySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferAdmin;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferPreviewStore;
use Art\Settings\Transfer\TransferService;
use Art\Settings\Transfer\TransferTab;
use WP_Mock;

class TransferTabTest extends TestCase {

	/** @var array<string, mixed> */
	protected array $wp_options = [];

	/** @var array<string, mixed> */
	protected array $transients = [];

	/** @var list<string> */
	protected array $log_lines = [];

	/** @var array<string, mixed> */
	protected array $get = [];

	protected int $current_user_id = 7;

	protected SpySettingsRepository $repository;

	protected TestableSettingsManager $manager;

	protected TransferLogger $logger;

	protected TransferService $service;

	protected TransferTab $tab;


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();

		if ( ! defined( 'ABSPATH' ) ) {

			define( 'ABSPATH', __DIR__ . '/' );
		}

		$this->wp_options = [];
		$this->transients = [];
		$this->log_lines  = [];
		$this->get        = [];

		$_GET = [];

		$this->repository = new SpySettingsRepository( [
			'mode'           => 'a',
			'limit'          => 7,
			'flag'           => false,
			'secret_field'   => 'option-secret-value',
			'excluded_field' => 'option-excluded-value',
			'foreign_key'    => 'option-foreign',
		] );

		$this->manager = new TestableSettingsManager( [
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
								'limit'          => new Number( [ 'label' => 'Лимит', 'default' => 7 ] ),
								'flag'           => new Toggle( [ 'label' => 'Флаг', 'default' => false ] ),
								'note'           => new Text( [ 'label' => 'Заметка', 'default' => '' ] ),
								'secret_field'   => new Text( [ 'label' => 'Секрет', 'sensitive' => true, 'default' => '' ] ),
								'excluded_field' => new Text( [ 'label' => 'Исключённое', 'default' => '' ] ),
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

		$this->service = new TransferService( $this->manager, $this->logger );
		$this->tab     = new TransferTab( $this->manager, $this->service, $this->logger );

		WP_Mock::userFunction( 'get_current_user_id', [
			'return' => function () {

				return $this->current_user_id;
			},
		] );

		WP_Mock::userFunction( 'admin_url', [
			'return' => static fn( $path = '' ): string => 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ),
		] );

		WP_Mock::userFunction( 'wp_create_nonce', [
			'return' => static fn( $action ): string => 'nonce-' . $action,
		] );

		WP_Mock::userFunction( 'esc_html', [
			'return' => static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ),
		] );

		WP_Mock::userFunction( 'esc_attr', [
			'return' => static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ),
		] );

		WP_Mock::userFunction( 'esc_url', [
			'return' => static fn( $url ): string => (string) $url,
		] );

		WP_Mock::userFunction( 'wp_kses_post', [
			'return' => static fn( $text ): string => (string) $text,
		] );

		WP_Mock::userFunction( 'wp_parse_args', [
			'return' => static function ( $args, $defaults = [] ) {

				return array_merge( $defaults, is_array( $args ) ? $args : [] );
			},
		] );

		WP_Mock::userFunction( 'apply_filters', [
			'return' => static function ( $hook, $value ) {

				return $value;
			},
		] );

		WP_Mock::userFunction( 'wp_unslash', [
			'return' => static fn( $value ) => $value,
		] );

		WP_Mock::userFunction( 'sanitize_key', [
			'return' => static fn( $value ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ),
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
	}


	protected function tearDown(): void {

		$_GET = [];

		parent::tearDown();
	}


	protected function render(): string {

		$renderer = new PageRenderer( $this->manager->get_config(), $this->manager->get_repository() );

		ob_start();
		$this->tab->render( $renderer );

		return (string) ob_get_clean();
	}


	protected function make_preview( array $fields, string $mode = 'merge' ): array {

		return $this->service->preview_from_json(
			(string) json_encode(
				[
					'schema'         => 'art-settings-transfer',
					'version'        => 1,
					'option_key'     => 'sklw_settings',
					'plugin'         => 'skl-wallet',
					'plugin_version' => '1.1.0',
					'exported_at'    => '2026-12-18T10:00:00+00:00',
					'fields'         => $fields,
				],
				JSON_UNESCAPED_UNICODE
			),
			$mode,
			7
		);
	}


	protected function backup_json( array $fields ): string {

		return (string) json_encode(
			[
				'schema'         => 'art-settings-transfer',
				'version'        => 1,
				'option_key'     => 'sklw_settings',
				'plugin'         => 'skl-wallet',
				'plugin_version' => '1.1.0',
				'exported_at'    => '2026-12-18T10:00:00+00:00',
				'fields'         => $fields,
			],
			JSON_UNESCAPED_UNICODE
		);
	}


	public function test_render_contains_export_and_import_controls_with_actions_and_nonces(): void {

		$html = $this->render();

		$this->assertStringContainsString( 'name="action"', $html );
		$this->assertStringContainsString( 'value="' . TransferAdmin::ACTION_EXPORT . '"', $html );
		$this->assertStringContainsString( 'value="' . TransferAdmin::ACTION_PREVIEW . '"', $html );
		$this->assertStringContainsString( 'formaction="https://example.test/wp-admin/admin-post.php"', $html );
		$this->assertStringContainsString( 'formenctype="multipart/form-data"', $html );
		$this->assertStringContainsString( 'name="option_key"', $html );
		$this->assertStringContainsString( 'value="sklw_settings"', $html );
		$this->assertStringContainsString( 'name="transfer_file"', $html );
		$this->assertStringContainsString( 'accept="application/json,.json"', $html );
		$this->assertStringContainsString( 'name="transfer_mode"', $html );
		$this->assertStringContainsString( 'не сохраняется на диск', preg_replace( '/\s+/u', ' ', $html ) );

		// Nonce для export и preview — разные поля, чтобы не перетирать друг друга.
		$this->assertStringContainsString( 'name="' . TransferAdmin::nonce_field( 'export' ) . '"', $html );
		$this->assertStringContainsString( 'name="' . TransferAdmin::nonce_field( 'preview' ) . '"', $html );
		$this->assertStringContainsString( 'value="nonce-art_settings_transfer_export_sklw_settings"', $html );
		$this->assertStringContainsString( 'value="nonce-art_settings_transfer_preview_sklw_settings"', $html );

		$this->assertStringContainsString( 'Экспорт настроек (JSON)', $html );
		$this->assertStringContainsString( 'Предпросмотр импорта', $html );
		$this->assertStringContainsString( 'Дополнить (только поля из файла)', $html );
		$this->assertStringContainsString( 'Заменить (все переносимые поля)', $html );
	}


	public function test_render_has_no_nested_form(): void {

		$html = $this->render();

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '</form>', $html );
	}


	public function test_export_apply_and_rollback_buttons_use_formnovalidate(): void {

		$preview = $this->make_preview( [ 'limit' => 15 ], 'merge' );

		$this->assertTrue( $preview['ok'] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];
		$with_preview                 = $this->render();

		// Поле transfer_file с required живёт в общей внешней форме: без
		// formnovalidate браузер блокирует сабмит экспорта и применения.
		$this->assertMatchesRegularExpression(
			'/<button[^>]*value="' . preg_quote( TransferAdmin::ACTION_EXPORT, '/' ) . '"[^>]*formnovalidate/',
			$with_preview
		);
		$this->assertMatchesRegularExpression(
			'/<button[^>]*value="' . preg_quote( TransferAdmin::ACTION_APPLY, '/' ) . '"[^>]*formnovalidate/',
			$with_preview
		);
		$this->assertMatchesRegularExpression(
			'/<input[^>]*name="transfer_file"[^>]*required/',
			$with_preview
		);
		// Кнопка предпросмотра обязана валидировать файл: required не обходим.
		$this->assertDoesNotMatchRegularExpression(
			'/<button[^>]*value="' . preg_quote( TransferAdmin::ACTION_PREVIEW, '/' ) . '"[^>]*formnovalidate/',
			$with_preview
		);

		unset( $_GET['ast_transfer_preview'] );

		// Replace создаёт слот бэкапа — появляется кнопка отката.
		$replace = $this->make_preview( [ 'limit' => 16 ], 'replace' );

		$this->assertTrue( $replace['ok'] );
		$this->assertTrue( $this->service->apply( $replace['preview_id'], 7 )['ok'] );

		$with_backup = $this->render();

		$this->assertMatchesRegularExpression(
			'/<button[^>]*value="' . preg_quote( TransferAdmin::ACTION_ROLLBACK, '/' ) . '"[^>]*formnovalidate/',
			$with_backup
		);
	}


	public function test_render_shows_only_field_ids_for_excluded_and_sensitive(): void {

		$html = $this->render();

		$this->assertStringContainsString( 'secret_field', $html );
		$this->assertStringContainsString( 'excluded_field', $html );
		$this->assertStringNotContainsString( 'option-secret-value', $html );
		$this->assertStringNotContainsString( 'option-excluded-value', $html );
		$this->assertStringNotContainsString( 'option-foreign', $html );
	}


	public function test_render_without_preview_hides_apply_block(): void {

		$html = $this->render();

		$this->assertStringNotContainsString( 'Предпросмотр импорта</h3>', $html );
		$this->assertStringNotContainsString( 'Применить импорт', $html );
		$this->assertStringNotContainsString( 'ast__transfer-diff', $html );
		$this->assertStringNotContainsString( TransferAdmin::ACTION_APPLY, $html );
	}


	public function test_render_without_backup_hides_rollback_block(): void {

		$html = $this->render();

		$this->assertStringNotContainsString( 'Откатить последний replace', $html );
		$this->assertStringNotContainsString( TransferAdmin::ACTION_ROLLBACK, $html );
	}


	public function test_preview_redirect_renders_diff_escaped_and_apply_controls(): void {

		$preview = $this->make_preview( [ 'limit' => 15, 'mode' => 'b', 'secret_field' => '<script>alert(1)</script>', 'emitted' => 'x' ] );

		$this->assertTrue( $preview['ok'] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];

		$html = $this->render();

		$this->assertStringContainsString( 'ast__transfer-diff', $html );
		$this->assertStringContainsString( 'Предпросмотр импорта</h3>', $html );
		$this->assertStringContainsString( 'Применить импорт', $html );
		$this->assertStringContainsString( 'value="' . TransferAdmin::ACTION_APPLY . '"', $html );
		$this->assertStringContainsString( 'name="preview_id"', $html );
		$this->assertStringContainsString( 'value="' . $preview['preview_id'] . '"', $html );
		$this->assertStringContainsString( 'value="nonce-art_settings_transfer_apply_sklw_settings"', $html );

		// Было → станет.
		$this->assertStringContainsString( '7', $html );
		$this->assertStringContainsString( '15', $html );
		$this->assertStringContainsString( 'Лимит', $html );
		$this->assertStringContainsString( 'limit', $html );
		$this->assertStringContainsString( 'is-changed', $html );

		// sensitive значение не попало ни в diff, ни в ошибки/warnings.
		$this->assertStringNotContainsString( '&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( 'option-secret-value', $html );

		// Предупреждение о sensitive и неизвестном поле выводится без значения.
		$this->assertStringContainsString( 'ast__transfer-warnings', $html );
		$this->assertStringContainsString( 'secret_field', $html );
		$this->assertStringContainsString( 'emitted', $html );
	}


	public function test_preview_with_html_value_is_escaped_in_diff(): void {

		$preview = $this->make_preview( [ 'note' => '<script>alert(1)</script>' ] );

		$this->assertTrue( $preview['ok'] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];

		$html = $this->render();

		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}


	public function test_render_escapes_script_in_unknown_warning(): void {

		$preview = $this->make_preview( [ 'evil<script>' => 'x' ] );

		$this->assertTrue( $preview['ok'] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];

		$html = $this->render();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'evil&lt;script&gt;', $html );
	}


	public function test_preview_for_foreign_user_is_not_shown(): void {

		$preview = $this->make_preview( [ 'limit' => 15 ] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];
		$this->current_user_id        = 99;

		$html = $this->render();

		$this->assertStringNotContainsString( 'Применить импорт', $html );
		$this->assertStringContainsString( 'Предпросмотр истёк или не найден', $html );
	}


	public function test_expired_preview_id_shows_warning_without_apply(): void {

		$_GET['ast_transfer_preview'] = str_repeat( 'a', 32 );

		$html = $this->render();

		$this->assertStringNotContainsString( 'Применить импорт', $html );
		$this->assertStringContainsString( 'Предпросмотр истёк или не найден', $html );
	}


	public function test_backup_info_block_rendered_only_when_slot_exists(): void {

		$preview = $this->make_preview( [ 'limit' => 15 ], 'replace' );

		$this->assertTrue( $preview['ok'] );

		$apply = $this->service->apply( $preview['preview_id'], 7 );

		$this->assertTrue( $apply['ok'] );

		$html = $this->render();

		$this->assertStringContainsString( 'Откатить последний replace', $html );
		$this->assertStringContainsString( 'value="' . TransferAdmin::ACTION_ROLLBACK . '"', $html );
		$this->assertStringContainsString( 'value="nonce-art_settings_transfer_rollback_sklw_settings"', $html );
		$this->assertStringContainsString( 'name="confirm_rollback"', $html );
		$this->assertStringContainsString( 'UTC', $html );
		$this->assertStringNotContainsString( 'option-secret-value', $html );
	}


	public function test_flash_notice_is_shown_and_deleted(): void {

		$this->transients[ TransferAdmin::flash_key( 7 ) ] = [
			'type'       => 'error',
			'error_code' => 'invalid_values',
			'errors'     => [ 'Поле «limit»: ожидается число.' ],
			'warnings'   => [ 'неизвестное поле `foo` пропущено' ],
		];
		$_GET['ast_transfer_error'] = 'invalid_values';

		$html = $this->render();

		$this->assertStringContainsString( 'Файл содержит недопустимые значения полей.', $html );
		$this->assertStringContainsString( 'Поле «limit»: ожидается число.', $html );
		$this->assertStringContainsString( 'неизвестное поле', $html );
		$this->assertArrayNotHasKey( TransferAdmin::flash_key( 7 ), $this->transients );
	}


	public function test_get_flags_render_applied_and_rolled_back_notices(): void {

		$_GET['ast_transfer_applied']     = '1';
		$_GET['ast_transfer_rolled_back'] = '1';

		$html = $this->render();

		$this->assertStringContainsString( 'Импорт применён.', $html );
		$this->assertStringContainsString( 'Настройки восстановлены из резервной копии.', $html );
	}


	public function test_get_error_code_unknown_falls_back_to_generic_message(): void {

		$_GET['ast_transfer_error'] = 'nope<script>';

		$html = $this->render();

		$this->assertStringContainsString( 'Ошибка импорта.', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}


	public function test_render_transfer_section_through_manager_outputs_tab(): void {

		ob_start();
		$this->manager->render_transfer_section( [ 'title' => 'Экспорт и импорт настроек' ], [] );

		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Экспорт настроек (JSON)', $html );
		$this->assertStringContainsString( 'Предпросмотр импорта', $html );
	}


	public function test_tab_logs_do_not_contain_field_values(): void {

		$preview = $this->make_preview( [ 'limit' => 1337 ] );

		$this->assertTrue( $preview['ok'] );

		$_GET['ast_transfer_preview'] = $preview['preview_id'];

		$this->render();

		$log = implode( "\n", $this->log_lines );

		$this->assertNotEmpty( $log );
		$this->assertStringContainsString( 'tab: рендер вкладки', $log );
		$this->assertStringNotContainsString( '1337', $log );
		$this->assertStringNotContainsString( 'option-secret-value', $log );
		$this->assertStringContainsString( 'sklw_settings', $log );
	}


	public function test_transfer_tab_not_added_when_disabled(): void {

		$manager = new TestableSettingsManager( [
			'option_key'     => 'sklw_settings',
			'plugin'         => 'skl-wallet',
			'plugin_version' => '1.1.0',
			'menu'           => [ 'menu_slug' => 'sklw-settings' ],
			'tabs'           => [],
		] );

		$this->assertArrayNotHasKey( 'transfer', $manager->get_normalized_tabs() );
	}
}
