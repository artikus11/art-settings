<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferLogger;
use Art\Settings\Transfer\TransferPreviewStore;
use Art\Settings\Transfer\TransferSchema;
use WP_Mock;

class TransferPreviewStoreTest extends TestCase {

	/** @var array<string, mixed> */
	protected array $transients = [];

	/** @var list<array{key:string, ttl:int}> */
	protected array $set_calls = [];

	/** @var list<string> */
	protected array $delete_calls = [];

	/** @var list<string> */
	protected array $log_lines = [];

	protected TransferLogger $logger;

	protected TransferPreviewStore $store;


	protected function setUp(): void {

		parent::setUp();

		$this->transients   = [];
		$this->set_calls    = [];
		$this->delete_calls = [];
		$this->log_lines    = [];
		$this->logger       = new TransferLogger(
			function ( string $line ): void {

				$this->log_lines[] = $line;
			},
			static fn( bool $enabled, string $level, string $message ): bool => true
		);

		$this->store = new TransferPreviewStore( $this->logger );

		WP_Mock::userFunction( 'set_transient', [
			'return' => function ( $key, $value, $ttl = 0 ) {

				$this->set_calls[]      = [ 'key' => (string) $key, 'ttl' => (int) $ttl ];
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

				$this->delete_calls[] = (string) $key;
				unset( $this->transients[ $key ] );

				return true;
			},
		] );
	}


	public function test_save_and_get_roundtrip_with_ttl(): void {

		$id = $this->store->save(
			7,
			'sklw_settings',
			'skl-wallet',
			'replace',
			[ 'cashback_percent' => 15, 'cashback_enabled' => '1' ],
			[ 'Неизвестное поле «foo» пропущено.' ]
		);

		$this->assertTrue( TransferPreviewStore::is_valid_id( $id ) );
		$this->assertCount( 1, $this->set_calls );
		$this->assertSame( 'ast_transfer_preview_' . $id, $this->set_calls[0]['key'] );
		$this->assertSame( TransferSchema::PREVIEW_TTL, $this->set_calls[0]['ttl'] );

		$payload = $this->store->get( $id, 7, 'sklw_settings' );

		$this->assertIsArray( $payload );
		$this->assertSame( 7, $payload['user_id'] );
		$this->assertSame( 'sklw_settings', $payload['option_key'] );
		$this->assertSame( 'skl-wallet', $payload['plugin'] );
		$this->assertSame( 'replace', $payload['mode'] );
		$this->assertSame( [ 'cashback_percent' => 15, 'cashback_enabled' => '1' ], $payload['candidate'] );
		$this->assertSame( [ 'Неизвестное поле «foo» пропущено.' ], $payload['warnings'] );
		$this->assertIsInt( $payload['created_at'] );
	}


	public function test_get_rejects_foreign_user_key_and_unknown_id(): void {

		$id = $this->store->save( 7, 'sklw_settings', 'skl-wallet', 'merge', [ 'limit' => 5 ] );

		$this->assertNull( $this->store->get( $id, 8, 'sklw_settings' ) );
		$this->assertNull( $this->store->get( $id, 7, 'other_option' ) );
		$this->assertNull( $this->store->get( '0123456789abcdef0123456789abcdef', 7, 'sklw_settings' ) );
		$this->assertNull( $this->store->get( '../../../etc/passwd', 7, 'sklw_settings' ) );
		$this->assertNull( $this->store->get( '', 7, 'sklw_settings' ) );

		$log = implode( "\n", $this->log_lines );
		$this->assertStringContainsString( 'user_mismatch', $log );
		$this->assertStringContainsString( 'option_mismatch', $log );
		$this->assertStringContainsString( 'invalid_id', $log );
	}


	public function test_get_returns_null_for_corrupted_payload(): void {

		$key = TransferPreviewStore::transient_key( str_repeat( 'a', 32 ) );

		$this->transients[ $key ] = [ 'user_id' => 7, 'option_key' => 'sklw_settings' ];

		$this->assertNull( $this->store->get( str_repeat( 'a', 32 ), 7, 'sklw_settings' ) );
	}


	public function test_delete_removes_transient_and_ignores_invalid_id(): void {

		$id = $this->store->save( 7, 'sklw_settings', 'skl-wallet', 'merge', [ 'limit' => 5 ] );

		$this->store->delete( $id );
		$this->assertSame( [ 'ast_transfer_preview_' . $id ], $this->delete_calls );
		$this->assertArrayNotHasKey( 'ast_transfer_preview_' . $id, $this->transients );

		$this->store->delete( 'bad-id' );
		$this->assertCount( 1, $this->delete_calls );
	}


	public function test_ids_are_unique(): void {

		$first  = TransferPreviewStore::generate_id();
		$second = TransferPreviewStore::generate_id();

		$this->assertNotSame( $first, $second );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $first );
	}


	public function test_logs_do_not_contain_candidate_values(): void {

		$this->store->save( 7, 'sklw_settings', 'skl-wallet', 'merge', [ 'secret_field' => 'secret-value-xyz' ] );

		$log = implode( "\n", $this->log_lines );
		$this->assertStringNotContainsString( 'secret-value-xyz', $log );
		$this->assertStringContainsString( 'sklw_settings', $log );
	}
}
