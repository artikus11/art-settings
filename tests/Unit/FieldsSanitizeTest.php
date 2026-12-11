<?php

namespace Art\Settings\Tests\Unit;

use Art\Settings\Fields\Checkbox;
use Art\Settings\Fields\ColorPicker;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Textarea;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\TestCase;

class FieldsSanitizeTest extends TestCase {

	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();
	}


	public function test_text_and_textarea_sanitize_strings(): void {

		$text     = new Text();
		$textarea = new Textarea();

		$this->assertSame( 'hello', $text->sanitize( '  hello  ' ) );
		$this->assertSame( 'line', $textarea->sanitize( '  line  ' ) );
	}


	public function test_number_keeps_int_or_float_and_falls_back_to_default(): void {

		$field = new Number( [ 'default' => 7 ] );

		$this->assertSame( 10, $field->sanitize( '10' ) );
		$this->assertSame( 1.5, $field->sanitize( '1.5' ) );
		$this->assertSame( 7, $field->sanitize( 'not-a-number' ) );
	}


	public function test_select_accepts_only_known_options(): void {

		$field = new Select( [
			'options' => [
				'usd' => 'USD',
				'eur' => 'EUR',
			],
			'default' => 'usd',
		] );

		$this->assertSame( 'eur', $field->sanitize( 'eur' ) );
		$this->assertSame( 'usd', $field->sanitize( 'btc' ) );
	}


	public function test_checkbox_casts_to_boolean(): void {

		$field = new Checkbox();

		$this->assertTrue( $field->sanitize( 'on' ) );
		$this->assertTrue( $field->sanitize( '1' ) );
		$this->assertFalse( $field->sanitize( null ) );
		$this->assertFalse( $field->sanitize( '0' ) );
	}


	public function test_color_picker_keeps_hex_and_rejects_invalid(): void {

		$field = new ColorPicker( [ 'default' => '#000000' ] );

		$this->assertSame( '#ff00aa', $field->sanitize( '#ff00aa' ) );
		$this->assertSame( '', $field->sanitize( 'red' ) );
	}


	public function test_toggle_casts_to_boolean(): void {

		$field = new Toggle();

		$this->assertTrue( $field->sanitize( '1' ) );
		$this->assertTrue( $field->sanitize( 'on' ) );
		$this->assertFalse( $field->sanitize( null ) );
		$this->assertFalse( $field->sanitize( '0' ) );
		$this->assertFalse( $field->sanitize( false ) );
	}


	public function test_repeater_sanitize_drops_rows_equal_to_defaults(): void {

		$repeater = new Repeater( [
			'fields' => [
				'id'     => new Number( [ 'default' => 0 ] ),
				'url'    => new Text( [ 'default' => '' ] ),
				'secret' => new Text( [ 'default' => '' ] ),
			],
		] );

		// Шаблонная строка DOM (['__INDEX__' → sanitize(null,...)]) и
		// добавленная-но-незаполненная строка (secret авто-заливается JS, но id/url пусты —
		// если бы автозаливка не сработала, все три поля были бы дефолтными).
		$result = $repeater->sanitize( [
			[ 'id' => 1, 'url' => 'https://a.example.com', 'secret' => 'sec-1' ],
			null,                              // шаблонная строка (['__INDEX__'][url] был null)
			[ 'id' => 0, 'url' => '', 'secret' => '' ],  // полностью дефолтная
		] );

		$this->assertSame(
			[ [ 'id' => 1, 'url' => 'https://a.example.com', 'secret' => 'sec-1' ] ],
			$result,
			'rows where every field equals its default are dropped'
		);
	}


	public function test_repeater_sanitize_keeps_partially_filled_rows(): void {

		$repeater = new Repeater( [
			'fields' => [
				'id'     => new Number( [ 'default' => 0 ] ),
				'url'    => new Text( [ 'default' => '' ] ),
				'secret' => new Text( [ 'default' => '' ] ),
			],
		] );

		$result = $repeater->sanitize( [
			[ 'id' => 0, 'url' => '', 'secret' => 'auto-filled-secret' ],
		] );

		$this->assertSame(
			[ [ 'id' => 0, 'url' => '', 'secret' => 'auto-filled-secret' ] ],
			$result,
			'row with any non-default value is kept (hub JS auto-fills secret; row-level filter decides)'
		);
	}


	public function test_repeater_sanitize_does_not_pad_min_rows(): void {

		$repeater = new Repeater( [
			'min_rows' => 2,
			'fields'   => [
				'title' => new Text( [ 'default' => '' ] ),
			],
		] );

		$this->assertSame(
			[],
			$repeater->sanitize( [] ),
			'sanitize must not pad up to min_rows — rendering pads for display, sanitize stores only real rows'
		);
	}


	public function test_repeater_sanitize_no_min_rows_padding_on_partial_data(): void {

		$repeater = new Repeater( [
			'min_rows' => 3,
			'fields'   => [
				'id'  => new Number( [ 'default' => 0 ] ),
				'url' => new Text( [ 'default' => '' ] ),
			],
		] );

		$result = $repeater->sanitize( [
			[ 'id' => 1, 'url' => 'https://a.example.com' ],
		] );

		$this->assertSame(
			[ [ 'id' => 1, 'url' => 'https://a.example.com' ] ],
			$result
		);
	}
}
