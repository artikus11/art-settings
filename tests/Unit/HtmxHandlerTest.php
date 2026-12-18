<?php

namespace Art\Settings\Tests\Unit;

use Art\Settings\Services\HtmxHandler;
use Art\Settings\Tests\TestCase;
use WP_Mock;

class HtmxHandlerTest extends TestCase {

	protected array $callback_log = [];

	protected array $sent = [];


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();
		$this->callback_log = [];
		$this->sent         = [];

		WP_Mock::userFunction( 'wp_unslash', [
			'return' => static function ( $value ) {

				return $value;
			},
		] );

		WP_Mock::userFunction( 'sanitize_key', [
			'return' => static function ( $value ) {

				return (string) $value;
			},
		] );

		WP_Mock::userFunction( 'wp_send_json_error', [
			'return' => static function ( $data, int $status = 400 ) {

				global $test_htmx_sent;

				$test_htmx_sent[] = [ 'error', $data, $status ];
			},
		] );

		WP_Mock::userFunction( 'wp_send_json_success', [
			'return' => static function ( $data ) {

				global $test_htmx_sent;

				$test_htmx_sent[] = [ 'success', $data ];
			},
		] );

		global $test_htmx_sent;

		$test_htmx_sent = [];
	}


	protected function tearDown(): void {

		global $test_htmx_sent;

		$test_htmx_sent = [];
		parent::tearDown();
	}


	private function create_handler( array $config = [] ): HtmxHandler {

		return new HtmxHandler( array_merge( [
			'menu' => [ 'capability' => 'manage_options' ],
		], $config ) );
	}


	private function stub_nonce( bool $valid ): void {

		WP_Mock::userFunction( 'wp_verify_nonce', [
			'return' => $valid ? 1 : false,
		] );
	}


	private function stub_capability( bool $allowed ): void {

		WP_Mock::userFunction( 'current_user_can', [
			'return' => $allowed,
		] );
	}


	/**
	 * Мок current_user_can с картой capability => bool.
	 *
	 * @param array<string, bool> $map
	 */
	private function stub_capability_map( array $map ): void {

		WP_Mock::userFunction( 'current_user_can', [
			'return' => static function ( string $capability ) use ( $map ): bool {

				return (bool) ( $map[ $capability ] ?? false );
			},
		] );
	}


	public function test_handle_dispatches_callback_from_config(): void {

		global $test_htmx_sent;

		$handler = $this->create_handler( [
			'htmx_callbacks' => [
				'run_cleanup' => static function ( array $args ): string {

					return 'cleaned:' . ( $args['limit'] ?? 'none' );
				},
			],
		] );

		$this->stub_nonce( true );
		$this->stub_capability( true );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'run_cleanup',
			'limit'      => '5',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'cleaned:5', $test_htmx_sent[0][1]['result'] );
	}


	public function test_handle_rejects_invalid_nonce(): void {

		global $test_htmx_sent;

		$handler = $this->create_handler();
		$this->stub_nonce( false );
		$this->stub_capability( true );

		$_POST = [
			'ast_nonce'  => 'bad',
			'ast_action' => 'anything',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 403, $test_htmx_sent[0][2] );
	}


	public function test_handle_unknown_action_returns_error(): void {

		global $test_htmx_sent;

		$handler = $this->create_handler();
		$this->stub_nonce( true );
		$this->stub_capability( true );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'missing',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 400, $test_htmx_sent[0][2] );
	}


	public function test_handle_dispatches_callback_from_filter(): void {

		global $test_htmx_sent;

		WP_Mock::onFilter( 'art_settings_htmx_callbacks' )
			->with( [] )
			->reply( [
				'flush_cache' => static function ( array $args ): string {

					return 'flushed';
				},
			] );

		$handler = $this->create_handler();
		$this->stub_nonce( true );
		$this->stub_capability( true );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'flush_cache',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'flushed', $test_htmx_sent[0][1]['result'] );
	}


	/**
	 * Regression: на сети несколько skl-плагинов подписаны на один фильтр.
	 * Конвенция подписчика — merge (array_merge( $maps, $own )): результат
	 * apply_filters — объединённая карта всех плагинов, и роутер резолвит
	 * действия каждого из них независимо от порядка загрузки. Подписчик,
	 * затирающий входящее значение («верни своё»), теряет чужие действия —
	 * этот контракт ловится regression-чеком сети на живых плагинах.
	 */
	public function test_handle_merges_callbacks_from_multiple_filter_subscribers(): void {

		global $test_htmx_sent;

		$handler = $this->create_handler();
		$this->stub_nonce( true );
		$this->stub_capability( true );

		// Результат цепочки merge-подписчиков: карты двух «плагинов» объединены.
		WP_Mock::onFilter( 'art_settings_htmx_callbacks' )
			->with( [] )
			->reply( [
				'plugin_a_action' => static function ( array $args ): string {

					return 'a';
				},
				'plugin_b_action' => static function ( array $args ): string {

					return 'b';
				},
			] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'plugin_a_action',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'a', $test_htmx_sent[0][1]['result'] );

		// И второй плагин тоже доступен.
		$test_htmx_sent = [];

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'plugin_b_action',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'b', $test_htmx_sent[0][1]['result'] );
	}


	/**
	 * Дескриптор с собственной capability диспатчится, даже когда базовая
	 * capability меню у пользователя отсутствует (кейс shop_manager: у него
	 * нет manage_options, но есть виртуальная capability чтения кошелька).
	 */
	public function test_descriptor_dispatches_with_own_capability_when_menu_cap_denied(): void {

		global $test_htmx_sent;

		$calls = 0;

		$handler = $this->create_handler( [
			'htmx_callbacks' => [
				'sklw_admin_tx' => [
					'callback'   => static function ( array $args ) use ( &$calls ): string {

						++$calls;

						return 'tx';
					},
					'capability' => 'sklw_read_wallet',
				],
			],
		] );

		$this->stub_nonce( true );
		$this->stub_capability_map( [
			'manage_options'   => false,
			'sklw_read_wallet' => true,
		] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'sklw_admin_tx',
		];

		$handler->handle();

		$this->assertSame( 1, $calls );
		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'tx', $test_htmx_sent[0][1]['result'] );
	}


	/**
	 * Дескриптор с недоступной capability — 403, колбек не вызывается
	 * (даже если базовая capability меню есть).
	 */
	public function test_descriptor_denied_when_capability_missing(): void {

		global $test_htmx_sent;

		$calls = 0;

		$handler = $this->create_handler( [
			'htmx_callbacks' => [
				'some_action' => [
					'callback'   => static function ( array $args ) use ( &$calls ): string {

						++$calls;

						return 'nope';
					},
					'capability' => 'unreachable_cap',
				],
			],
		] );

		$this->stub_nonce( true );
		$this->stub_capability_map( [
			'manage_options'  => true,
			'unreachable_cap' => false,
		] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'some_action',
		];

		$handler->handle();

		$this->assertSame( 0, $calls );
		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 403, $test_htmx_sent[0][2] );
	}


	/**
	 * Дескриптор без 'capability' наследует базовую capability меню.
	 */
	public function test_descriptor_without_capability_uses_menu_cap(): void {

		global $test_htmx_sent;

		$calls = 0;

		$handler = $this->create_handler( [
			'htmx_callbacks' => [
				'default_cap_action' => [
					'callback' => static function ( array $args ) use ( &$calls ): string {

						++$calls;

						return 'ok';
					},
				],
			],
		] );

		$this->stub_nonce( true );
		$this->stub_capability_map( [ 'manage_options' => true ] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'default_cap_action',
		];

		$handler->handle();

		$this->assertSame( 1, $calls );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
	}


	/**
	 * Plain callable при отсутствии базовой capability — 403
	 * (обратная совместимость: без дескриптора проверяется menu.capability).
	 */
	public function test_plain_callable_denied_for_non_admin(): void {

		global $test_htmx_sent;

		$calls = 0;

		$handler = $this->create_handler( [
			'htmx_callbacks' => [
				'admin_only_action' => static function ( array $args ) use ( &$calls ): string {

					++$calls;

					return 'nope';
				},
			],
		] );

		$this->stub_nonce( true );
		$this->stub_capability_map( [ 'manage_options' => false ] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'admin_only_action',
		];

		$handler->handle();

		$this->assertSame( 0, $calls );
		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 403, $test_htmx_sent[0][2] );
	}


	/**
	 * Неизвестный action для пользователя без базовой capability — 403
	 * (раньше был бы 400: не раскрываем существование actions не-админам).
	 */
	public function test_unknown_action_returns_403_for_non_admin(): void {

		global $test_htmx_sent;

		$handler = $this->create_handler();

		$this->stub_nonce( true );
		$this->stub_capability_map( [ 'manage_options' => false ] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'missing',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 403, $test_htmx_sent[0][2] );
	}


	/**
	 * Дескриптор из фильтра art_settings_htmx_callbacks диспатчится
	 * по собственной capability.
	 */
	public function test_filter_descriptor_dispatches_with_own_capability(): void {

		global $test_htmx_sent;

		$calls = 0;

		WP_Mock::onFilter( 'art_settings_htmx_callbacks' )
			->with( [] )
			->reply( [
				'filtered_descriptor_action' => [
					'callback'   => static function ( array $args ) use ( &$calls ): string {

						++$calls;

						return 'from-filter';
					},
					'capability' => 'sklw_read_wallet',
				],
			] );

		$handler = $this->create_handler();
		$this->stub_nonce( true );
		$this->stub_capability_map( [
			'manage_options'   => false,
			'sklw_read_wallet' => true,
		] );

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'filtered_descriptor_action',
		];

		$handler->handle();

		$this->assertSame( 1, $calls );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'from-filter', $test_htmx_sent[0][1]['result'] );
	}


	/**
	 * Merge подписчиков: один отдаёт дескриптор, другой plain callable —
	 * оба диспатчатся согласно своим capability.
	 */
	public function test_descriptor_and_plain_callable_merge_across_subscribers(): void {

		global $test_htmx_sent;

		WP_Mock::onFilter( 'art_settings_htmx_callbacks' )
			->with( [] )
			->reply( [
				'descriptor_action' => [
					'callback'   => static function ( array $args ): string {

						return 'desc';
					},
					'capability' => 'sklw_read_wallet',
				],
				'plain_action'      => static function ( array $args ): string {

					return 'plain';
				},
			] );

		$handler = $this->create_handler();
		$this->stub_nonce( true );
		$this->stub_capability_map( [
			'manage_options'   => false,
			'sklw_read_wallet' => true,
		] );

		// Дескриптор доступен пользователю с собственной capability.
		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'descriptor_action',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'success', $test_htmx_sent[0][0] );
		$this->assertSame( 'desc', $test_htmx_sent[0][1]['result'] );

		// Plain callable тому же пользователю недоступен (базовой capability нет).
		$test_htmx_sent = [];

		$_POST = [
			'ast_nonce'  => 'abc',
			'ast_action' => 'plain_action',
		];

		$handler->handle();

		$this->assertSame( 1, count( $test_htmx_sent ) );
		$this->assertSame( 'error', $test_htmx_sent[0][0] );
		$this->assertSame( 403, $test_htmx_sent[0][2] );
	}
}