<?php

namespace Art\Settings\Tests\Unit;

use Art\Settings\Fields\Text;
use Art\Settings\Repositories\SettingsRepository;
use Art\Settings\Tests\Support\InMemorySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;

class SettingsManagerTransferTest extends TestCase {

	protected function make_config( array $overrides = [] ): array {

		return array_replace_recursive( [
			'option_key' => 'sklw_settings',
			'menu'       => [ 'menu_slug' => 'sklw-settings' ],
			'tabs'       => [
				'general' => [
					'label'    => 'General',
					'sections' => [
						'main' => [
							'title'  => 'Main',
							'fields' => [
								'api_key' => new Text( [ 'label' => 'API' ] ),
							],
						],
					],
				],
			],
		], $overrides );
	}


	public function test_transfer_tab_absent_by_default(): void {

		$manager = new TestableSettingsManager( $this->make_config() );

		$this->assertFalse( $manager->is_transfer_enabled() );
		$this->assertArrayNotHasKey( 'transfer', $manager->get_normalized_tabs() );
	}


	public function test_transfer_tab_added_when_opt_in_enabled(): void {

		$manager = new TestableSettingsManager( $this->make_config( [ 'transfer' => true ] ) );

		$this->assertTrue( $manager->is_transfer_enabled() );

		$tabs = $manager->get_normalized_tabs();

		$this->assertArrayHasKey( 'transfer', $tabs );
		$this->assertSame( 'Экспорт/Импорт', $tabs['transfer']['label'] );
		$this->assertFalse( $tabs['transfer']['save_button'] );

		$section = $tabs['transfer']['sections']['transfer'];
		$this->assertTrue( is_callable( $section['callback'] ) );
		$this->assertSame( [ $manager, 'render_transfer_section' ], $section['callback'] );
		$this->assertNotContains( 'transfer', array_keys( $manager->get_registered_fields() ) );
	}


	public function test_plugin_defined_transfer_tab_is_not_overwritten(): void {

		$manager = new TestableSettingsManager( $this->make_config( [
			'transfer' => true,
			'tabs'     => [
				'transfer' => [
					'label'    => 'Свой перенос',
					'sections' => [],
				],
			],
		] ) );

		$tabs = $manager->get_normalized_tabs();

		$this->assertSame( 'Свой перенос', $tabs['transfer']['label'] );
		$this->assertSame( [], $tabs['transfer']['sections'] );
	}


	public function test_transfer_enabled_requires_strict_true(): void {

		foreach ( [ false, 1, 'true', '1', null ] as $value ) {
			$manager = new TestableSettingsManager( $this->make_config( [ 'transfer' => $value ] ) );

			$this->assertFalse( $manager->is_transfer_enabled() );
			$this->assertArrayNotHasKey( 'transfer', $manager->get_normalized_tabs() );
		}
	}


	public function test_getters_expose_config_repository_option_key_and_fields(): void {

		$manager = new TestableSettingsManager( $this->make_config() );
		$repo    = new InMemorySettingsRepository( [ 'api_key' => 'x' ] );
		$manager->set_repository( $repo );

		$this->assertSame( 'sklw_settings', $manager->get_option_key() );
		$this->assertSame( $repo, $manager->get_repository() );
		$this->assertInstanceOf( SettingsRepository::class, $manager->get_repository() );
		$this->assertArrayHasKey( 'tabs', $manager->get_config() );

		$fields = $manager->get_registered_fields();
		$this->assertArrayHasKey( 'api_key', $fields );
		$this->assertInstanceOf( Text::class, $fields['api_key'] );
		$this->assertSame( 'api_key', $fields['api_key']->get_id() );
	}


	public function test_get_plugin_slug_prefers_plugin_then_plugin_file_then_option_key(): void {

		$from_plugin = new TestableSettingsManager( $this->make_config( [
			'plugin'      => 'skl-wallet',
			'plugin_file' => 'C:/plugins/skl-other/skl-other.php',
		] ) );
		$this->assertSame( 'skl-wallet', $from_plugin->get_plugin_slug() );

		$from_file = new TestableSettingsManager( $this->make_config( [
			'plugin_file' => 'C:/plugins/skl-wallet/skl-wallet.php',
		] ) );
		$this->assertSame( 'skl-wallet', $from_file->get_plugin_slug() );

		$from_dir = new TestableSettingsManager( $this->make_config( [
			'plugin_dir' => 'C:/plugins/skl-feed/',
		] ) );
		$this->assertSame( 'skl-feed', $from_dir->get_plugin_slug() );

		$from_key = new TestableSettingsManager( $this->make_config() );
		$this->assertSame( 'sklw_settings', $from_key->get_plugin_slug() );
	}


	public function test_transfer_exclude_is_normalized_to_unique_strings(): void {

		$manager = new TestableSettingsManager( $this->make_config( [
			'plugin'          => 'skl-wallet',
			'transfer_exclude' => [ 'secret_field', 'api_key', 'secret_field', '', null, 42, [ 'nested' ] ],
		] ) );

		$this->assertSame( [ 'secret_field', 'api_key', '42' ], $manager->get_transfer_exclude() );

		$empty = new TestableSettingsManager( $this->make_config( [ 'transfer_exclude' => 'not-an-array' ] ) );
		$this->assertSame( [], $empty->get_transfer_exclude() );

		$missing = new TestableSettingsManager( $this->make_config() );
		$this->assertSame( [], $missing->get_transfer_exclude() );
	}
}
