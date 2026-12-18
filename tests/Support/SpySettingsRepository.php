<?php

namespace Art\Settings\Tests\Support;

use Art\Settings\Repositories\SettingsRepository;

/**
 * Spy-репозиторий для тестов Transfer: считает вызовы update()/clear_cache()/
 * reset()/delete(), хранит «БД» отдельно от кэша, не обращаясь к
 * WordPress-функциям.
 */
class SpySettingsRepository extends SettingsRepository {

	public int $get_calls = 0;

	public int $update_calls = 0;

	public int $clear_cache_calls = 0;

	public int $reset_calls = 0;

	public int $delete_calls = 0;

	/**
	 * @var list<array>
	 */
	public array $updated_data = [];

	public bool $update_result = true;

	/**
	 * «БД» опции — переживает clear_cache().
	 *
	 * @var array
	 */
	public array $stored = [];


	public function __construct( array $data = [], string $option_key = 'test_option' ) {

		parent::__construct( $option_key );
		$this->cache  = $data;
		$this->stored = $data;
	}


	public function get(): array {

		++$this->get_calls;

		if ( null === $this->cache ) {

			$this->cache = $this->stored;
		}

		return $this->cache;
	}


	public function update( array $data ): bool {

		++$this->update_calls;
		$this->updated_data[] = $data;

		if ( ! $this->update_result ) {

			return false;
		}

		$this->cache  = $data;
		$this->stored = $data;

		return true;
	}


	public function clear_cache(): void {

		++$this->clear_cache_calls;
		$this->cache = null;
	}


	public function reset(): bool {

		++$this->reset_calls;
		$this->cache  = [];
		$this->stored = [];

		return true;
	}


	public function delete(): bool {

		++$this->delete_calls;
		$this->cache  = null;
		$this->stored = [];

		return true;
	}
}
