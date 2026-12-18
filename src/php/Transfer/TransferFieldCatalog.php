<?php

namespace Art\Settings\Transfer;

use Art\Settings\Fields\Button;
use Art\Settings\Fields\Field;
use Art\Settings\SettingsManager;

/**
 * Белый список переносимых полей настроек.
 *
 * В каталог не попадают:
 * - кнопки (Button) — не данные;
 * - sensitive-поля (Field::is_sensitive_tree(), включая Repeater с любым
 *   sensitive-подполем рекурсивно);
 * - поля из transfer_exclude конфига настроек.
 */
final class TransferFieldCatalog {

	/**
	 * Все зарегистрированные поля (id → Field).
	 *
	 * @var array<string, Field>
	 */
	private array $registered = [];

	/**
	 * Переносимые поля (id → Field).
	 *
	 * @var array<string, Field>
	 */
	private array $transferable = [];

	/**
	 * Непереносимые зарегистрированные поля: id → причина (sensitive|excluded).
	 *
	 * @var array<string, string>
	 */
	private array $ignored = [];


	/**
	 * Создаёт каталог из зарегистрированных полей и списка исключений.
	 *
	 * @param array $registered_fields Поля из SettingsManager::get_registered_fields().
	 * @param array $exclude_ids       Исключённые id (SettingsManager::get_transfer_exclude()).
	 */
	public function __construct( array $registered_fields, array $exclude_ids = [] ) {

		$exclude = array_map( 'strval', $exclude_ids );

		foreach ( $registered_fields as $field_id => $field ) {

			if ( ! is_object( $field ) || ! $field instanceof Field ) {

				continue;
			}

			$id = (string) $field_id;

			$this->registered[ $id ] = $field;

			$is_sensitive = method_exists( $field, 'is_sensitive_tree' ) ? (bool) $field->is_sensitive_tree() : false;

			if ( $is_sensitive ) {

				$this->ignored[ $id ] = 'sensitive';

				continue;
			}

			if ( $field instanceof Button || in_array( $id, $exclude, true ) ) {

				$this->ignored[ $id ] = 'excluded';

				continue;
			}

			$this->transferable[ $id ] = $field;
		}
	}


	public static function from_manager( SettingsManager $manager ): self {

		return new self(
			$manager->get_registered_fields(),
			$manager->get_transfer_exclude()
		);
	}


	/**
	 * @return array<string, Field>
	 */
	public function transferable(): array {

		return $this->transferable;
	}


	/**
	 * Id всех непереносимых зарегистрированных полей (sensitive/excluded/Button).
	 *
	 * @return list<string>
	 */
	public function excluded_ids(): array {

		return array_keys( $this->ignored );
	}


	/**
	 * Id sensitive-полей (для UI/логов — только имена, без значений).
	 *
	 * @return list<string>
	 */
	public function sensitive_ids(): array {

		return array_keys( array_filter( $this->ignored, static fn( string $reason ): bool => 'sensitive' === $reason ) );
	}


	public function is_registered( string $id ): bool {

		return isset( $this->registered[ $id ] );
	}


	public function is_transferable( string $id ): bool {

		return isset( $this->transferable[ $id ] );
	}


	public function get( string $id ): ?Field {

		return $this->transferable[ $id ] ?? null;
	}


	/**
	 * Причина, по которой зарегистрированное поле не переносится:
	 * sensitive|excluded; null — переносится или не зарегистрировано.
	 */
	public function ignore_reason( string $id ): ?string {

		return $this->ignored[ $id ] ?? null;
	}
}
