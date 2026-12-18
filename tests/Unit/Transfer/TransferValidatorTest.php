<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Button;
use Art\Settings\Fields\Checkbox;
use Art\Settings\Fields\ColorPicker;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Radio;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Textarea;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferFieldCatalog;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferSchema;
use Art\Settings\Transfer\TransferValidator;

class TransferValidatorTest extends TestCase {

	protected TransferLogger $logger;

	/** @var list<string> */
	protected array $log_lines = [];


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();
		$this->log_lines = [];
		$this->logger    = new TransferLogger(
			function ( string $line ): void {

				$this->log_lines[] = $line;
			},
			static fn( bool $enabled, string $level, string $message ): bool => true
		);
	}


	protected function make_catalog(): TransferFieldCatalog {

		return new TransferFieldCatalog(
			[
				'mode'        => new Select( [ 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'a' ] ),
				'radio_mode'  => new Radio( [ 'options' => [ 'x' => 'X', 'y' => 'Y' ], 'default' => 'x' ] ),
				'limit'       => new Number( [ 'default' => 7 ] ),
				'flag'        => new Toggle(),
				'check'       => new Checkbox(),
				'color'       => new ColorPicker( [ 'default' => '#000000' ] ),
				'title'       => new Text(),
				'description' => new Textarea(),
				'items'       => new Repeater( [
					'max_rows' => 2,
					'fields'   => [
						'name'  => new Text( [ 'default' => '' ] ),
						'count' => new Number( [ 'default' => 0 ] ),
					],
				] ),
				'secret'      => new Text( [ 'sensitive' => true ] ),
				'excluded'    => new Text(),
				'btn'         => new Button(),
			],
			[ 'excluded' ]
		);
	}


	protected function envelope( array $fields ): array {

		return TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1.1.0', $fields );
	}


	public function test_valid_envelope_produces_sanitized_fields(): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope(
				[
					'mode'        => 'b',
					'limit'       => '42',
					'flag'        => '1',
					'check'       => false,
					'color'       => '#ff00aa',
					'title'       => '  Заголовок  ',
					'description' => ' текст ',
					'items'       => [
						[ 'name' => 'one', 'count' => '2' ],
					],
				]
			),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertTrue( $result['ok'] );
		$this->assertSame( '', $result['error_code'] );
		$this->assertSame( [], $result['errors'] );
		$this->assertSame( [], $result['warnings'] );
		$this->assertSame(
			[
				'mode'        => 'b',
				'limit'       => 42,
				'flag'        => true,
				'check'       => false,
				'color'       => '#ff00aa',
				'title'       => 'Заголовок',
				'description' => 'текст',
				'items'       => [
					[ 'name' => 'one', 'count' => 2 ],
				],
			],
			$result['fields']
		);
	}


	public function test_unknown_sensitive_and_excluded_keys_are_warnings_and_ignored(): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope( [
				'foo'      => 'bar',
				'secret'   => 'super-secret-value',
				'excluded' => 'excluded-value',
				'btn'      => 'button-value',
				'title'    => 'ok',
			] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertTrue( $result['ok'] );
		$this->assertSame( [ 'title' => 'ok' ], $result['fields'] );
		$this->assertSame(
			[
				'foo'      => 'unknown',
				'secret'   => 'sensitive',
				'excluded' => 'excluded',
				'btn'      => 'excluded',
			],
			$result['ignored']
		);
		$this->assertCount( 4, $result['warnings'] );

		$warnings = implode( "\n", $result['warnings'] );
		$this->assertStringContainsString( 'foo', $warnings );
		$this->assertStringContainsString( 'secret', $warnings );
		$this->assertStringContainsString( 'excluded', $warnings );

		foreach ( array_merge( $result['warnings'], $result['errors'] ) as $message ) {

			$this->assertStringNotContainsString( 'super-secret-value', $message );
			$this->assertStringNotContainsString( 'excluded-value', $message );
			$this->assertStringNotContainsString( 'button-value', $message );
		}
	}


	public function test_sensitive_value_is_not_logged(): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope( [
				'secret' => [ 'nested' => 'secret-payload' ],
				'title'  => 'ok',
			] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'sensitive', $result['ignored']['secret'] );
		$this->assertNotEmpty( $this->log_lines );

		foreach ( $this->log_lines as $line ) {

			$this->assertStringNotContainsString( 'secret-payload', $line );
		}
	}


	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function invalid_value_cases_provider(): array {

		return [
			'invalid select'          => [ [ 'mode' => 'zzz' ] ],
			'select array'            => [ [ 'mode' => [ 'a' ] ] ],
			'select bool'             => [ [ 'mode' => true ] ],
			'invalid radio'           => [ [ 'radio_mode' => 'zzz' ] ],
			'number not numeric'      => [ [ 'limit' => 'abc' ] ],
			'number bool'             => [ [ 'limit' => true ] ],
			'invalid toggle'          => [ [ 'flag' => 'yes' ] ],
			'invalid toggle int'      => [ [ 'flag' => 2 ] ],
			'checkbox null'           => [ [ 'check' => null ] ],
			'color named'             => [ [ 'color' => 'red' ] ],
			'color not string'        => [ [ 'color' => 123 ] ],
			'text null'               => [ [ 'title' => null ] ],
			'textarea array'          => [ [ 'description' => [ 'x' ] ] ],
			'repeater string'         => [ [ 'items' => 'not-a-list' ] ],
			'repeater assoc'          => [ [ 'items' => [ 'name' => 'assoc' ] ] ],
			'repeater non-array row'  => [ [ 'items' => [ 'just-a-string' ] ] ],
			'repeater invalid nested' => [ [ 'items' => [ [ 'count' => 'not-a-number' ] ] ] ],
		];
	}


	/**
	 * @dataProvider invalid_value_cases_provider
	 *
	 * @param array<string, mixed> $invalid_fields
	 */
	public function test_invalid_values_block_import( array $invalid_fields ): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope( array_merge( [ 'title' => 'valid value' ], $invalid_fields ) ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'invalid_values', $result['error_code'] );
		$this->assertSame( [], $result['fields'] );
		$this->assertNotEmpty( $result['errors'] );

		foreach ( $result['errors'] as $message ) {

			$this->assertStringContainsString( 'Поле «', $message );
			$this->assertStringNotContainsString( 'valid value', $message );
		}
	}


	public function test_errors_do_not_contain_field_values(): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope( [
				'title' => 'valid-title',
				'mode'  => 'secret-invalid-mode-value',
				'limit' => 'secret-invalid-number',
				'items' => [
					[ 'name' => 'secret-row-name', 'count' => 'secret-row-count' ],
				],
			] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertFalse( $result['ok'] );
		$this->assertCount( 3, $result['errors'] );

		$all = implode( "\n", array_merge( $result['errors'], $result['warnings'] ) );

		$this->assertStringNotContainsString( 'secret-invalid-mode-value', $all );
		$this->assertStringNotContainsString( 'secret-invalid-number', $all );
		$this->assertStringNotContainsString( 'secret-row-name', $all );
		$this->assertStringNotContainsString( 'secret-row-count', $all );
		$this->assertStringNotContainsString( 'valid-title', $all );

		foreach ( $this->log_lines as $line ) {

			$this->assertStringNotContainsString( 'secret-', $line );
		}
	}


	public function test_repeater_too_many_rows_is_warning_only_and_unknown_subfield_warns(): void {

		$validator = new TransferValidator( $this->logger );

		$result = $validator->validate_envelope(
			$this->envelope( [
				'items' => [
					[ 'name' => 'a', 'count' => '1', 'extra' => 'unknown-sub' ],
					[ 'name' => 'b', 'count' => '2' ],
					[ 'name' => 'c', 'count' => '3' ],
				],
			] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		);

		$this->assertTrue( $result['ok'] );
		$this->assertCount( 2, $result['warnings'] );

		$warnings = implode( "\n", $result['warnings'] );
		$this->assertStringContainsString( 'extra', $warnings );
		$this->assertStringContainsString( '3', $warnings );
		$this->assertStringContainsString( '2', $warnings );

		// Санитайз репитера обрезает до 2 строк.
		$this->assertCount( 2, $result['fields']['items'] );
	}


	public function test_number_boundary_values(): void {

		$validator = new TransferValidator();

		$this->assertTrue( $validator->validate_envelope(
			$this->envelope( [ 'limit' => '1.5' ] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		)['ok'] );

		$this->assertFalse( $validator->validate_envelope(
			$this->envelope( [ 'limit' => '1e400' ] ),
			'sklw_settings',
			'skl-wallet',
			$this->make_catalog()
		)['ok'] );
	}


	public function test_toggle_and_checkbox_accept_boolean_representations(): void {

		$validator = new TransferValidator();

		foreach ( [ true, false, 0, 1, '0', '1', 'true', 'false', 'TRUE', ' False ' ] as $value ) {

			$result = $validator->validate_envelope(
				$this->envelope( [ 'flag' => $value ] ),
				'sklw_settings',
				'skl-wallet',
				$this->make_catalog()
			);

			$this->assertTrue( $result['ok'], var_export( $value, true ) );
		}
	}


	public function test_target_mismatch_fails_with_target_error_code(): void {

		$validator = new TransferValidator();

		$result = $validator->validate_envelope(
			$this->envelope( [ 'title' => 'x' ] ),
			'other_option',
			'other-plugin',
			$this->make_catalog()
		);

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'target', $result['error_code'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertSame( [], $result['fields'] );
	}


	public function test_validate_value_returns_first_error_or_null(): void {

		$validator = new TransferValidator();
		$field     = new Select( [ 'options' => [ 'a' => 'A' ] ] );
		$field->set_id( 'mode' );

		$this->assertNull( $validator->validate_value( $field, 'a' ) );
		$this->assertStringContainsString( 'mode', (string) $validator->validate_value( $field, 'b' ) );

		$int_options = new Select( [ 'options' => [ 1 => 'One', 2 => 'Two' ] ] );
		$int_options->set_id( 'num' );

		$this->assertNull( $validator->validate_value( $int_options, '1' ) );
		$this->assertNull( $validator->validate_value( $int_options, 2 ) );
	}
}
