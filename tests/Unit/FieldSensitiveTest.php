<?php

namespace Art\Settings\Tests\Unit;

use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Tests\TestCase;
use WP_Mock;

class FieldSensitiveTest extends TestCase {

	protected function setUp(): void {

		parent::setUp();

		WP_Mock::userFunction( 'esc_attr', [
			'return' => static fn( $value ) => (string) $value,
		] );
	}


	public function test_sensitive_flag_is_extracted_and_not_rendered_as_attribute(): void {

		$field = new Select( [
			'label'     => 'Токен',
			'sensitive' => true,
			'options'   => [
				'a' => 'A',
				'b' => 'B',
			],
			'data-role' => 'token',
		] );

		$this->assertTrue( $field->is_sensitive() );
		$this->assertTrue( $field->is_sensitive_tree() );
		$this->assertNull( $field->get_attribute( 'sensitive' ) );
		$this->assertStringNotContainsString( 'sensitive', $field->get_rendered_attributes() );
		$this->assertStringContainsString( 'data-role="token"', $field->get_rendered_attributes() );
	}


	public function test_regular_field_is_not_sensitive(): void {

		$field = new Text( [ 'label' => 'Обычное поле' ] );

		$this->assertFalse( $field->is_sensitive() );
		$this->assertFalse( $field->is_sensitive_tree() );
		$this->assertSame( '', $field->get_rendered_attributes() );
	}


	public function test_repeater_with_sensitive_subfield_is_sensitive_tree(): void {

		$repeater = new Repeater( [
			'fields' => [
				'url'    => new Text( [ 'label' => 'URL' ] ),
				'secret' => new Text( [ 'label' => 'Секрет', 'sensitive' => true ] ),
			],
		] );

		$this->assertFalse( $repeater->is_sensitive() );
		$this->assertTrue( $repeater->has_sensitive_subfield() );
		$this->assertTrue( $repeater->is_sensitive_tree() );
	}


	public function test_regular_repeater_is_not_sensitive_tree(): void {

		$repeater = new Repeater( [
			'fields' => [
				'title' => new Text( [ 'label' => 'Заголовок' ] ),
			],
		] );

		$this->assertFalse( $repeater->has_sensitive_subfield() );
		$this->assertFalse( $repeater->is_sensitive_tree() );
	}


	public function test_nested_repeater_with_sensitive_subfield_is_sensitive_tree(): void {

		$inner = new Repeater( [
			'fields' => [
				'secret' => new Text( [ 'sensitive' => true ] ),
			],
		] );

		$outer = new Repeater( [
			'fields' => [
				'items' => $inner,
			],
		] );

		$this->assertTrue( $outer->has_sensitive_subfield() );
		$this->assertTrue( $outer->is_sensitive_tree() );
	}


	public function test_repeater_marked_sensitive_is_sensitive_tree(): void {

		$repeater = new Repeater( [
			'sensitive' => true,
			'fields'    => [
				'title' => new Text(),
			],
		] );

		$this->assertTrue( $repeater->is_sensitive() );
		$this->assertTrue( $repeater->is_sensitive_tree() );
	}
}
