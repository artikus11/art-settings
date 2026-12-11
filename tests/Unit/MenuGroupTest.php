<?php

namespace Art\Settings\Tests\Unit;

use Art\Settings\MenuGroup;
use Art\Settings\Tests\TestCase;
use WP_Mock;

class MenuGroupTest extends TestCase {

	protected function setUp(): void {

		parent::setUp();
		MenuGroup::reset_for_tests();

		// WP_Mock (эта версия) не определяет has_action глобально — стабим вручную.
		WP_Mock::userFunction( 'has_action' )->andReturn( false );
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			static function ( string $tag, $value ) {
				return $value;
			}
		);
	}


	protected function tearDown(): void {

		MenuGroup::reset_for_tests();
		unset( $GLOBALS['submenu'] );

		parent::tearDown();
	}


	private function make_group( array $overrides = [] ): MenuGroup {

		return MenuGroup::create( array_merge( [
			'menu_title'  => 'Платёжные хабы',
			'menu_slug'   => 'skl-payment-hubs',
			'icon'        => 'dashicons-money-alt',
			'position'    => 56,
			'anchor'      => 'skl-core-settings',
			'description' => 'desc-group',
		], $overrides ) );
	}


	private function stub_menu_functions( array &$menu_registered, array &$submenu_registered ): void {

		WP_Mock::userFunction( 'add_menu_page' )->andReturnUsing(
			static function ( ...$args ) use ( &$menu_registered ) {
				$menu_registered = $args;

				return '';
			}
		);
		WP_Mock::userFunction( 'add_submenu_page' )->andReturnUsing(
			static function ( ...$args ) use ( &$submenu_registered ) {
				$submenu_registered = $args;

				return '';
			}
		);
	}


	private function stub_render_functions(): void {

		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			static function ( array $args, string $url ): string {
				return $url . '?page=' . (string) ( $args['page'] ?? '' );
			}
		);
		WP_Mock::userFunction( 'admin_url' )->andReturnUsing(
			static function ( string $path = '' ): string {
				return 'https://example.org/wp-admin/' . $path;
			}
		);
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			static function ( $text ): string {
				return (string) $text;
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnUsing(
			static function ( $url ): string {
				return (string) $url;
			}
		);
	}


	public function test_create_returns_instance_with_config(): void {

		$group = $this->make_group();

		$this->assertSame( 'skl-payment-hubs', $group->get_menu_slug() );
		$this->assertSame( [], $group->members(), 'create() без add_member() — пустой реестр членов' );
	}


	public function test_create_is_singleton_per_slug(): void {

		$first  = $this->make_group();
		$second = $this->make_group( [ 'menu_title' => 'Другой заголовок' ] );

		$this->assertSame( $first, $second, 'повторный create() с тем же slug — тот же экземпляр' );
	}


	public function test_create_registers_admin_menu_once_at_priority_5(): void {

		WP_Mock::expectActionAdded( 'admin_menu', [ $this->anything(), 'add_section_menu' ], 5, 1 );
		WP_Mock::expectActionAdded( 'admin_enqueue_scripts', [ $this->anything(), 'enqueue_overview_assets' ], 10, 1 );

		// Первый create() вешает хуки; повторный create() с тем же slug — singleton,
		// add_action больше не вызывается (регистрация строго один раз).
		$first = MenuGroup::create( [ 'menu_title' => 'X', 'menu_slug' => 'skl-payment-hubs' ] );
		MenuGroup::create( [ 'menu_title' => 'Y', 'menu_slug' => 'skl-payment-hubs' ] );

		$this->assertSame( 'skl-payment-hubs', $first->get_menu_slug() );

		WP_Mock::assertHooksAdded();
	}


	public function test_add_member_accumulates_metadata(): void {

		$group = $this->make_group();

		$group->add_member( [
			'menu_title'  => 'PaymentsGate Hub',
			'menu_slug'   => 'skl-pgh-settings',
			'description' => 'desc-1',
		] );
		$group->add_member( [
			'menu_title'  => 'BeGetaway Hub',
			'menu_slug'   => 'skl-hub-sites',
			'description' => 'desc-2',
		] );

		$members = $group->members();

		$this->assertCount( 2, $members );
		$this->assertSame( 'PaymentsGate Hub', $members[0]['menu_title'] );
		$this->assertSame( 'skl-hub-sites', $members[1]['menu_slug'] );
	}


	public function test_add_member_skips_empty_slug_and_duplicates(): void {

		$group = $this->make_group();

		$group->add_member( [ 'menu_title' => 'Без слага' ] );
		$group->add_member( [ 'menu_title' => 'A', 'menu_slug' => 'slug-a' ] );
		$group->add_member( [ 'menu_title' => 'A-дубль', 'menu_slug' => 'slug-a' ] );

		$this->assertCount( 1, $group->members(), 'пустой слаг и дубликат пропущены' );
	}


	public function test_add_section_menu_fail_open_when_no_members(): void {

		WP_Mock::userFunction( 'add_menu_page' )->never();
		WP_Mock::userFunction( 'add_submenu_page' )->never();

		$this->make_group()->add_section_menu();

		$this->addToAssertionCount( 1 );
	}


	public function test_add_section_menu_creates_top_level_menu_with_overview(): void {

		$group = $this->make_group();

		$group->add_member( [
			'menu_title'  => 'PaymentsGate Hub',
			'menu_slug'   => 'skl-pgh-settings',
			'description' => 'desc',
		] );

		$menu_registered    = [];
		$submenu_registered = [];
		$this->stub_menu_functions( $menu_registered, $submenu_registered );

		WP_Mock::expectFilterAdded( 'custom_menu_order', '__return_true' );
		WP_Mock::expectFilterAdded( 'menu_order', [ $group, 'reorder_after' ] );

		$group->add_section_menu();

		$this->assertSame( 'Платёжные хабы', $menu_registered[0] ?? null, 'page_title' );
		$this->assertSame( 'Платёжные хабы', $menu_registered[1] ?? null, 'menu_title' );
		$this->assertSame( 'manage_options', $menu_registered[2] ?? null, 'capability' );
		$this->assertSame( 'skl-payment-hubs', $menu_registered[3] ?? null, 'top-level slug = слаг группы' );
		$this->assertSame( 'dashicons-money-alt', $menu_registered[5] ?? null, 'icon' );
		$this->assertSame( 56, $menu_registered[6] ?? null, 'position' );

		$this->assertSame( 'skl-payment-hubs', $submenu_registered[0] ?? null, '«Обзор» в родителе-группе' );
		$this->assertSame( 'skl-payment-hubs', $submenu_registered[4] ?? null, '«Обзор» — страница top-level (канон WP)' );

		WP_Mock::assertHooksAdded();
	}


	public function test_add_section_menu_without_anchor_does_not_reorder(): void {

		$group = $this->make_group( [ 'anchor' => '' ] );

		$group->add_member( [ 'menu_title' => 'Hub', 'menu_slug' => 'hub-slug' ] );

		$menu_registered    = [];
		$submenu_registered = [];
		$this->stub_menu_functions( $menu_registered, $submenu_registered );

		// anchor пуст — add_filter не вызывается ни разу (mock без ожиданий = запрет вызова).
		$filters_added = 0;
		WP_Mock::userFunction( 'add_filter' )->andReturnUsing(
			static function () use ( &$filters_added ) {
				$filters_added++;

				return true;
			}
		);

		$group->add_section_menu();

		$this->assertSame( 0, $filters_added, 'anchor пуст — custom_menu_order/menu_order не вешаются' );
	}


	public function test_reorder_after_moves_group_right_after_anchor(): void {

		$order = [ 'index.php', 'edit.php', 'upload.php', 'skl-core-settings', 'edit-comments.php', 'skl-payment-hubs', 'woocommerce' ];

		$result = $this->make_group()->reorder_after( $order );

		$this->assertSame(
			[ 'index.php', 'edit.php', 'upload.php', 'skl-core-settings', 'skl-payment-hubs', 'edit-comments.php', 'woocommerce' ],
			array_values( $result ),
			'раздел встаёт сразу после якоря'
		);
	}


	public function test_reorder_keeps_order_when_anchor_missing(): void {

		$order = [ 'index.php', 'skl-payment-hubs' ];

		$this->assertSame( $order, $this->make_group()->reorder_after( $order ), 'нет якоря — порядок не тронут' );
	}


	public function test_reorder_keeps_order_when_group_already_before_anchor(): void {

		$order = [ 'index.php', 'skl-payment-hubs', 'skl-core-settings' ];

		$this->assertSame( $order, $this->make_group()->reorder_after( $order ), 'раздел уже раньше — не трогаем' );
	}


	public function test_reorder_keeps_order_when_group_missing(): void {

		$order = [ 'index.php', 'skl-core-settings' ];

		$this->assertSame( $order, $this->make_group()->reorder_after( $order ), 'нет раздела — порядок не тронут' );
	}


	public function test_cards_from_submenu_with_member_meta(): void {

		$group = $this->make_group();

		$group->add_member( [
			'menu_title'  => 'PaymentsGate Hub',
			'menu_slug'   => 'skl-pgh-settings',
			'description' => 'desc-pg',
		] );
		$group->add_member( [
			'menu_title'  => 'BeGetaway Hub',
			'menu_slug'   => 'skl-hub-sites',
			'description' => 'desc-bg',
		] );

		$GLOBALS['submenu']['skl-payment-hubs'] = [
			// «Обзор» — страница top-level (первая запись подменю), в карточки не попадает.
			[ 'Обзор', 'manage_options', 'skl-payment-hubs' ],
			[ 'PaymentsGate Hub', 'manage_options', 'skl-pgh-settings' ],
			[ 'BeGetaway Hub', 'manage_woocommerce', 'skl-hub-sites' ],
		];

		$this->stub_render_functions();

		ob_start();
		$group->render_overview();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'desc-pg', $html, 'описание из метаданных члена' );
		$this->assertStringContainsString( 'skl-hub-sites', $html, 'карточка BeGetaway из подменю' );
		$this->assertSame( 2, substr_count( $html, 'menu-group-card postbox' ), 'две карточки: члены без «Обзора»' );
	}


	public function test_render_overview_empty_without_submenu(): void {

		$this->stub_render_functions();

		ob_start();
		$this->make_group()->render_overview();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Активных членов раздела нет', $html );
	}


	public function test_enqueue_overview_assets_guarded_by_hook_suffix(): void {

		WP_Mock::userFunction( 'wp_style_is' )->never();

		$this->make_group()->enqueue_overview_assets( 'toplevel_page_other-page' );

		$this->addToAssertionCount( 1 );
	}


	public function test_enqueue_overview_assets_enqueues_registered_lib_style(): void {

		WP_Mock::userFunction( 'wp_style_is' )->andReturnUsing(
			static function ( string $handle, string $status = 'enqueued' ) {
				return 'ast-dashboard-style' === $handle && 'registered' === $status;
			}
		);
		WP_Mock::userFunction( 'wp_enqueue_style' )->once()->with( 'ast-dashboard-style' );

		$this->make_group()->enqueue_overview_assets( 'toplevel_page_skl-payment-hubs' );

		WP_Mock::assertHooksAdded();
	}
}
