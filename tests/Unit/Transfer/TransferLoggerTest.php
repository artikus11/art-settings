<?php

namespace Art\Settings\Tests\Unit\Transfer;

use Art\Settings\Tests\TestCase;
use Art\Settings\Transfer\TransferLogger;

class TransferLoggerTest extends TestCase {

	protected function make_logger( array &$lines, ?callable $filter = null ): TransferLogger {

		return new TransferLogger(
			static function ( string $line ) use ( &$lines ): void {

				$lines[] = $line;
			},
			$filter
		);
	}


	public function test_debug_info_warning_are_suppressed_without_wp_debug(): void {

		$lines  = [];
		$logger = $this->make_logger( $lines );

		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			$logger->debug( 'debug message' );
			$logger->info( 'info message' );
			$logger->warning( 'warning message' );

			$this->assertSame( [], $lines );
		} else {
			$this->markTestSkipped( 'WP_DEBUG включён в окружении.' );
		}
	}


	public function test_error_is_always_written(): void {

		$lines  = [];
		$logger = $this->make_logger( $lines );

		$logger->error( 'failure', [ 'option_key' => 'sklw_settings' ] );

		$this->assertCount( 1, $lines );
		$this->assertSame(
			'[art-settings][transfer] failure {"option_key":"sklw_settings"}',
			$lines[0]
		);
	}


	public function test_filter_can_enable_debug_or_disable_error(): void {

		$lines  = [];
		$logger = $this->make_logger( $lines, static fn( bool $enabled, string $level, string $message ): bool => true );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->markTestSkipped( 'WP_DEBUG включён в окружении.' );
		}

		$logger->debug( 'dbg' );

		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( '[art-settings][transfer] dbg', $lines[0] );
	}


	public function test_error_can_be_disabled_by_filter(): void {

		$lines  = [];
		$logger = $this->make_logger( $lines, static fn( bool $enabled, string $level, string $message ): bool => false );

		$logger->error( 'failure' );

		$this->assertSame( [], $lines );
	}


	public function test_context_drops_nested_values_and_truncates_strings(): void {

		$lines  = [];
		$logger = $this->make_logger( $lines );

		$logger->error( 'ctx', [
			'option_key' => 'sklw_settings',
			'fields'     => [ 'api_key', 'secret' ],
			'nested'     => [ 'api_key' => 'secret-value' ],
			'long'       => str_repeat( 'x', 300 ),
			'count'      => 3,
			'flag'       => true,
		] );

		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( '"fields":["api_key","secret"]', $lines[0] );
		$this->assertStringNotContainsString( 'secret-value', $lines[0] );
		$this->assertStringNotContainsString( 'nested', $lines[0] );
		$this->assertStringContainsString( '"count":3', $lines[0] );
		$this->assertStringContainsString( '"flag":true', $lines[0] );
		$this->assertStringNotContainsString( str_repeat( 'x', 201 ), $lines[0] );
	}


	public function test_field_names_returns_only_keys(): void {

		$this->assertSame(
			[ 'cashback_enabled', 'rates' ],
			TransferLogger::field_names( [
				'cashback_enabled' => '1',
				'rates'            => [ [ 'currency' => 'RUB' ] ],
			] )
		);
	}
}
