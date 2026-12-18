<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Button;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferFieldCatalog;

class TransferFieldCatalogTest extends TestCase {

	public function test_catalog_filters_buttons_sensitive_repeaters_and_excluded(): void {

		$fields = [
			'api_key'         => new Text( [ 'label' => 'API' ] ),
			'secret'          => new Text( [ 'label' => 'Secret', 'sensitive' => true ] ),
			'secret_repeater' => new Repeater( [
				'fields' => [
					'url'    => new Text(),
					'secret' => new Text( [ 'sensitive' => true ] ),
				],
			] ),
			'nested_secret'   => new Repeater( [
				'fields' => [
					'inner' => new Repeater( [
						'fields' => [
							'token' => new Text( [ 'sensitive' => true ] ),
						],
					] ),
				],
			] ),
			'excluded_field'  => new Number(),
			'action'          => new Button( [ 'action' => 'do' ] ),
			'plain_repeater'  => new Repeater( [
				'fields' => [
					'url' => new Text(),
				],
			] ),
			'not_a_field'     => 'string',
		];

		$catalog = new TransferFieldCatalog( $fields, [ 'excluded_field' ] );

		$this->assertSame(
			[ 'api_key', 'plain_repeater' ],
			array_keys( $catalog->transferable() )
		);
		$this->assertTrue( $catalog->is_transferable( 'api_key' ) );
		$this->assertFalse( $catalog->is_transferable( 'secret' ) );
		$this->assertFalse( $catalog->is_transferable( 'secret_repeater' ) );
		$this->assertFalse( $catalog->is_transferable( 'excluded_field' ) );
		$this->assertFalse( $catalog->is_transferable( 'action' ) );
		$this->assertFalse( $catalog->is_transferable( 'not_a_field' ) );

		$this->assertTrue( $catalog->is_registered( 'secret' ) );
		$this->assertTrue( $catalog->is_registered( 'action' ) );
		$this->assertFalse( $catalog->is_registered( 'not_a_field' ) );

		$this->assertSame( 'sensitive', $catalog->ignore_reason( 'secret' ) );
		$this->assertSame( 'sensitive', $catalog->ignore_reason( 'secret_repeater' ) );
		$this->assertSame( 'sensitive', $catalog->ignore_reason( 'nested_secret' ) );
		$this->assertSame( 'excluded', $catalog->ignore_reason( 'excluded_field' ) );
		$this->assertSame( 'excluded', $catalog->ignore_reason( 'action' ) );
		$this->assertNull( $catalog->ignore_reason( 'api_key' ) );

		$this->assertSame(
			[ 'secret', 'secret_repeater', 'nested_secret' ],
			$catalog->sensitive_ids()
		);
		$this->assertEqualsCanonicalizing(
			[ 'secret', 'secret_repeater', 'nested_secret', 'excluded_field', 'action' ],
			$catalog->excluded_ids()
		);
	}


	public function test_catalog_from_manager_uses_manager_fields_and_exclude(): void {

		$manager = new TestableSettingsManager( [
			'option_key'       => 'my_option',
			'transfer_exclude' => [ 'excluded' ],
			'menu'             => [ 'menu_slug' => 'my-settings' ],
			'tabs'             => [
				'general' => [
					'label'    => 'General',
					'sections' => [
						'main' => [
							'fields' => [
								'plain'    => new Text(),
								'excluded' => new Text(),
								'secret'   => new Text( [ 'sensitive' => true ] ),
								'btn'      => new Button(),
							],
						],
					],
				],
			],
		] );

		$catalog = TransferFieldCatalog::from_manager( $manager );

		$this->assertSame( [ 'plain' ], array_keys( $catalog->transferable() ) );
		$this->assertSame( 'excluded', $catalog->ignore_reason( 'excluded' ) );
		$this->assertSame( 'sensitive', $catalog->ignore_reason( 'secret' ) );
	}


	public function test_catalog_drops_non_field_values(): void {

		$catalog = new TransferFieldCatalog( [
			'null_field' => null,
			'array_field' => [ 'x' => 1 ],
			'text'        => new Select( [ 'options' => [ 'a' => 'A' ] ] ),
		] );

		$this->assertSame( [ 'text' ], array_keys( $catalog->transferable() ) );
	}
}
