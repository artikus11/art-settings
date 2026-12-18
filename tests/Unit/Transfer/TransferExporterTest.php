<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Fields\Button;
use Art\Settings\Fields\Number;
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Toggle;
use Art\Settings\Tests\Support\InMemorySettingsRepository;
use Art\Settings\Tests\Support\TestableSettingsManager;
use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferExporter;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferSchema;
use WP_Mock;

class TransferExporterTest extends TestCase {

	/** @var list<string> */
	protected array $log_lines = [];

	/**
	 * @var callable(bool, string, string): bool|null
	 */
	protected $log_filter = null;


	protected function setUp(): void {

		parent::setUp();
		$this->stub_wp_sanitizers();
		$this->log_lines  = [];
		$this->log_filter = null;

		WP_Mock::userFunction( 'sanitize_file_name', [
			'return' => static function ( $value ): string {

				$value = (string) $value;
				$value = (string) preg_replace( '/[^A-Za-z0-9._\-]+/', '-', $value );
				$value = (string) preg_replace( '/\.{2,}/', '.', $value );

				return trim( $value, '.-' );
			},
		] );
	}


	protected function make_manager( array $option = [] ): TestableSettingsManager {

		$manager = new TestableSettingsManager( [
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
								'mode'           => new Select( [ 'options' => [ 'a' => 'A', 'b' => 'B' ], 'default' => 'a' ] ),
								'limit'          => new Number( [ 'default' => 7 ] ),
								'flag'           => new Toggle( [ 'default' => false ] ),
								'rates'          => new Repeater( [
									'default' => [ [ 'currency' => 'RUB', 'percent' => 5 ] ],
									'fields'  => [
										'currency' => new Text( [ 'default' => '' ] ),
										'percent'  => new Number( [ 'default' => 0 ] ),
									],
								] ),
								'secret_field'   => new Text( [ 'sensitive' => true ] ),
								'excluded_field' => new Text(),
								'action'         => new Button( [ 'action' => 'do' ] ),
							],
						],
					],
				],
			],
		] );

		$manager->set_repository( new InMemorySettingsRepository( $option ) );

		return $manager;
	}


	public function test_export_contains_only_transferable_fields_and_metadata(): void {

		$manager = $this->make_manager( [
			'mode'           => 'b',
			'limit'          => 15,
			'flag'           => true,
			'secret_field'   => 'top-secret-token',
			'excluded_field' => 'excluded-value',
			'foreign_key'    => 'foreign-value',
			'action'         => 'btn-value',
		] );

		$exporter = new TransferExporter( $manager, null, new TransferLogger( function ( string $line ): void {

			$this->log_lines[] = $line;
		} ) );

		$envelope = $exporter->export_array();

		$this->assertSame( TransferSchema::SCHEMA, $envelope['schema'] );
		$this->assertSame( TransferSchema::VERSION, $envelope['version'] );
		$this->assertSame( 'sklw_settings', $envelope['option_key'] );
		$this->assertSame( 'skl-wallet', $envelope['plugin'] );
		$this->assertSame( '1.1.0', $envelope['plugin_version'] );
		$this->assertNotEmpty( $envelope['exported_at'] );

		$this->assertSame( [ 'mode', 'limit', 'flag', 'rates' ], array_keys( $envelope['fields'] ) );
		$this->assertSame( 'b', $envelope['fields']['mode'] );
		$this->assertSame( 15, $envelope['fields']['limit'] );
		$this->assertTrue( $envelope['fields']['flag'] );

		// Отсутствующее в опции поле получает дефолт поля.
		$this->assertSame( [ [ 'currency' => 'RUB', 'percent' => 5 ] ], $envelope['fields']['rates'] );

		$json = $exporter->export_json();

		$this->assertStringNotContainsString( 'top-secret-token', $json );
		$this->assertStringNotContainsString( 'excluded-value', $json );
		$this->assertStringNotContainsString( 'foreign-value', $json );
		$this->assertStringNotContainsString( 'secret_field', $json );
		$this->assertStringNotContainsString( 'excluded_field', $json );
		$this->assertStringNotContainsString( 'action', $json );

		$decoded = TransferSchema::decode( $json );
		$this->assertTrue( $decoded['ok'] );
		$envelope['exported_at'] = $decoded['envelope']['exported_at'];
		$this->assertSame( $envelope, $decoded['envelope'] );
	}


	public function test_export_defaults_when_option_empty(): void {

		$manager  = $this->make_manager( [] );
		$exporter = new TransferExporter( $manager );

		$envelope = $exporter->export_array();

		$this->assertSame(
			[
				'mode'  => 'a',
				'limit' => 7,
				'flag'  => false,
				'rates' => [ [ 'currency' => 'RUB', 'percent' => 5 ] ],
			],
			$envelope['fields']
		);
	}


	public function test_export_logs_names_and_counts_without_values(): void {

		$manager = $this->make_manager( [
			'mode'         => 'secret-mode-value',
			'secret_field' => 'secret-token',
		] );

		$this->log_filter = static fn( bool $enabled, string $level, string $message ): bool => true;

		$exporter = new TransferExporter( $manager, null, new TransferLogger(
			function ( string $line ): void {

				$this->log_lines[] = $line;
			},
			$this->log_filter
		) );

		$exporter->export_json();

		$this->assertNotEmpty( $this->log_lines );

		$all = implode( "\n", $this->log_lines );
		$this->assertStringContainsString( 'sklw_settings', $all );
		$this->assertStringContainsString( 'skl-wallet', $all );
		$this->assertStringContainsString( 'secret_field', $all );
		$this->assertStringNotContainsString( 'secret-mode-value', $all );
		$this->assertStringNotContainsString( 'secret-token', $all );
	}


	public function test_suggested_filename_is_safe_and_has_json_extension(): void {

		$manager = $this->makeManagerWithWeirdSlug( 'My Plugin/../Evil' );

		$exporter = new TransferExporter( $manager );
		$filename = $exporter->suggested_filename();

		$this->assertStringEndsWith( '.json', $filename );
		$this->assertStringNotContainsString( '..', $filename );
		$this->assertStringNotContainsString( '/', $filename );
		$this->assertStringNotContainsString( '\\', $filename );
		$this->assertStringNotContainsString( '.json.json', $filename );
		$this->assertMatchesRegularExpression( '/-\d{8}-\d{6}\.json$/', $filename );

		$normal_exporter = new TransferExporter( $this->make_manager() );
		$normal          = $normal_exporter->suggested_filename();
		$this->assertMatchesRegularExpression( '/^skl-wallet-sklw_settings-\d{8}-\d{6}\.json$/', $normal );
	}


	protected function makeManagerWithWeirdSlug( string $slug ): TestableSettingsManager {

		$manager = new TestableSettingsManager( [
			'option_key' => 'sklw_settings',
			'plugin'     => $slug,
			'menu'       => [ 'menu_slug' => 'sklw-settings' ],
			'tabs'       => [],
		] );

		$manager->set_repository( new InMemorySettingsRepository( [] ) );

		return $manager;
	}


	public function test_repeated_export_is_stable_except_exported_at(): void {

		$manager  = $this->make_manager( [ 'mode' => 'b', 'limit' => 10 ] );
		$exporter = new TransferExporter( $manager );

		$first  = $exporter->export_array();
		$second = $exporter->export_array();

		$this->assertSame( $first['fields'], $second['fields'] );
		$this->assertSame( $first['schema'], $second['schema'] );
		$this->assertSame( $first['option_key'], $second['option_key'] );

		$first['exported_at']  = '';
		$second['exported_at'] = '';
		$this->assertSame( $first, $second );
	}
}
