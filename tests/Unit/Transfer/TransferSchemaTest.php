<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferSchema;

class TransferSchemaTest extends TestCase {

	public function test_build_envelope_contains_metadata(): void {

		$envelope = TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1.1.0', [ 'a' => 1 ] );

		$this->assertSame( TransferSchema::SCHEMA, $envelope['schema'] );
		$this->assertSame( TransferSchema::VERSION, $envelope['version'] );
		$this->assertSame( 'sklw_settings', $envelope['option_key'] );
		$this->assertSame( 'skl-wallet', $envelope['plugin'] );
		$this->assertSame( '1.1.0', $envelope['plugin_version'] );
		$this->assertSame( [ 'a' => 1 ], $envelope['fields'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $envelope['exported_at'] );
	}


	public function test_encode_decode_roundtrip(): void {

		$envelope = TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1.1.0', [
			'title' => 'Привет',
			'list'  => [ 1, 2, 3 ],
		] );

		$json = TransferSchema::encode( $envelope );
		$data = TransferSchema::decode( $json );

		$this->assertTrue( $data['ok'] );
		$this->assertSame( '', $data['error_code'] );
		$this->assertSame( $envelope, $data['envelope'] );
		$this->assertStringContainsString( 'Привет', $json, 'кириллица не должна экранироваться' );
	}


	public function test_decode_empty_string(): void {

		$data = TransferSchema::decode( '   ' );

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'empty', $data['error_code'] );
		$this->assertNull( $data['envelope'] );
	}


	public function test_decode_invalid_json(): void {

		$data = TransferSchema::decode( '{"broken": ' );

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'invalid_json', $data['error_code'] );
	}


	public function test_decode_rejects_list_top_level(): void {

		$data = TransferSchema::decode( '[1, 2, 3]' );

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'structure', $data['error_code'] );
	}


	public function test_decode_rejects_wrong_schema(): void {

		$envelope             = TransferSchema::build_envelope( 'a', 'b', '1', [] );
		$envelope['schema']   = 'other-schema';

		$data = TransferSchema::decode( TransferSchema::encode( $envelope ) );

		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'schema', $data['error_code'] );
	}


	public function test_decode_rejects_wrong_version_and_string_version(): void {

		$envelope            = TransferSchema::build_envelope( 'a', 'b', '1', [] );
		$envelope['version'] = 2;

		$data = TransferSchema::decode( TransferSchema::encode( $envelope ) );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'version', $data['error_code'] );

		$envelope['version'] = '1';
		$data                = TransferSchema::decode( TransferSchema::encode( $envelope ) );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'version', $data['error_code'] );
	}


	public function test_decode_rejects_missing_fields_and_non_object_fields(): void {

		$envelope = TransferSchema::build_envelope( 'a', 'b', '1', [] );

		$missing = $envelope;
		unset( $missing['fields'] );
		$data = TransferSchema::decode( TransferSchema::encode( $missing ) );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'structure', $data['error_code'] );

		$list_fields             = $envelope;
		$list_fields['fields']   = [ 'one', 'two' ];
		$data                    = TransferSchema::decode( TransferSchema::encode( $list_fields ) );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'structure', $data['error_code'] );
	}


	public function test_decode_rejects_missing_required_metadata(): void {

		$base = TransferSchema::build_envelope( 'a', 'b', '1', [] );

		foreach ( [ 'option_key', 'plugin', 'exported_at', 'plugin_version' ] as $key ) {
			$envelope = $base;
			unset( $envelope[ $key ] );

			$data = TransferSchema::decode( TransferSchema::encode( $envelope ) );
			$this->assertFalse( $data['ok'], $key );
			$this->assertSame( 'structure', $data['error_code'], $key );
		}

		$empty_option                 = $base;
		$empty_option['option_key']   = '  ';
		$data                         = TransferSchema::decode( TransferSchema::encode( $empty_option ) );
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'structure', $data['error_code'] );
	}


	public function test_decode_size_limit_boundary(): void {

		$envelope = TransferSchema::build_envelope( 'a', 'b', '1', [] );
		$json     = TransferSchema::encode( $envelope );

		// Добиваем валидный JSON пробелами ровно до лимита и на байт больше.
		$padded = $json . str_repeat( ' ', TransferSchema::MAX_FILE_SIZE - strlen( $json ) );

		$this->assertSame( TransferSchema::MAX_FILE_SIZE, strlen( $padded ) );
		$this->assertTrue( TransferSchema::decode( $padded )['ok'] );

		$too_large = $padded . ' ';
		$this->assertFalse( TransferSchema::decode( $too_large )['ok'] );
		$this->assertSame( 'too_large', TransferSchema::decode( $too_large )['error_code'] );
	}


	public function test_decode_logs_failure_without_raw_json_or_values(): void {

		$lines    = [];
		$logger   = new TransferLogger( static function ( string $line ) use ( &$lines ): void {

			$lines[] = $line;
		} );
		$envelope = TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1', [ 'secret' => 'top-secret' ] );
		$envelope['schema'] = 'wrong';
		$json               = TransferSchema::encode( $envelope );

		$result = TransferSchema::decode( $json, $logger );

		$this->assertFalse( $result['ok'] );
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( '[art-settings][transfer]', $lines[0] );
		$this->assertStringContainsString( 'schema', $lines[0] );
		$this->assertStringContainsString( 'sklw_settings', $lines[0] );
		$this->assertStringNotContainsString( 'top-secret', $lines[0] );
	}


	public function test_decode_success_logs_debug_without_field_values(): void {

		$lines  = [];
		$logger = new TransferLogger( static function ( string $line ) use ( &$lines ): void {

			$lines[] = $line;
		} );

		$json   = TransferSchema::encode( TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1', [ 'api_key' => 'secret-value' ] ) );
		$result = TransferSchema::decode( $json, $logger );

		$this->assertTrue( $result['ok'] );
		// WP_DEBUG не определён в тестовом окружении — debug подавлен.
		$this->assertSame( [], $lines );
	}


	public function test_validate_target(): void {

		$envelope = TransferSchema::build_envelope( 'sklw_settings', 'skl-wallet', '1', [] );

		$ok = TransferSchema::validate_target( $envelope, 'sklw_settings', 'skl-wallet' );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( '', $ok['error_code'] );

		$wrong_option = TransferSchema::validate_target( $envelope, 'other_option', 'skl-wallet' );
		$this->assertFalse( $wrong_option['ok'] );
		$this->assertSame( 'target', $wrong_option['error_code'] );
		$this->assertCount( 1, $wrong_option['errors'] );
		$this->assertStringContainsString( 'other_option', $wrong_option['errors'][0] );

		$wrong_plugin = TransferSchema::validate_target( $envelope, 'sklw_settings', 'other-plugin' );
		$this->assertFalse( $wrong_plugin['ok'] );
		$this->assertSame( 'target', $wrong_plugin['error_code'] );
		$this->assertCount( 1, $wrong_plugin['errors'] );

		$both = TransferSchema::validate_target( $envelope, 'x', 'y' );
		$this->assertCount( 2, $both['errors'] );
	}


	public function test_backup_option_key(): void {

		$this->assertSame( 'sklw_settings_ast_transfer_backup', TransferSchema::backup_option_key( 'sklw_settings' ) );
	}
}
