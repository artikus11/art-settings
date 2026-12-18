<?php

namespace Art\Settings\Fields;

use Art\Settings\Renderers\PageRenderer;

class Repeater extends Field {

	protected array $fields = [];

	protected int $min_rows = 1;

	protected ?int $max_rows = null;

	protected string $button_label = '';

	protected string $row_label = '';


	public function __construct( array $args = [] ) {

		$this->fields       = $args['fields'] ?? [];
		$this->min_rows     = max( 0, (int) ( $args['min_rows'] ?? 1 ) );
		$this->max_rows     = isset( $args['max_rows'] ) ? max( $this->min_rows, (int) $args['max_rows'] ) : null;
		$this->button_label = (string) ( $args['button_label'] ?? '' );
		$this->row_label    = (string) ( $args['row_label'] ?? '' );

		unset( $args['fields'], $args['min_rows'], $args['max_rows'], $args['button_label'], $args['row_label'] );

		parent::__construct( $args );
	}


	/**
	 * @return array<string, \Art\Settings\Fields\Field>
	 */
	public function get_fields(): array {

		return $this->fields;
	}


	public function get_min_rows(): int {

		return $this->min_rows;
	}


	public function get_max_rows(): ?int {

		return $this->max_rows;
	}


	public function get_button_label(): string {

		return '' !== $this->button_label ? $this->button_label : 'Добавить';
	}


	public function get_row_label(): string {

		return $this->row_label;
	}


	/**
	 * Есть ли среди подполей (рекурсивно, включая вложенные Repeater)
	 * sensitive-поле: такой Repeater исключается из Transfer целиком.
	 */
	public function has_sensitive_subfield(): bool {

		foreach ( $this->fields as $field_object ) {
			if ( ! is_object( $field_object ) || ! method_exists( $field_object, 'is_sensitive_tree' ) ) {
				continue;
			}

			if ( $field_object->is_sensitive_tree() ) {
				return true;
			}
		}

		return false;
	}


	public function is_sensitive_tree(): bool {

		return $this->is_sensitive() || $this->has_sensitive_subfield();
	}


	public function get_template_name(): string {

		return 'repeater';
	}


	public function sanitize( mixed $value ): array {

		if ( ! is_array( $value ) ) {
			return (array) ( $this->get_default() ?? [] );
		}

		$rows = [];

		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$normalized_row = [];

			foreach ( $this->fields as $field_id => $field_object ) {
				if ( ! is_object( $field_object ) || ! method_exists( $field_object, 'sanitize' ) ) {
					continue;
				}

				$normalized_row[ $field_id ] = $field_object->sanitize( $row[ $field_id ] ?? null );
			}

			// Строки, где каждое поле равно своему дефолту, отбрасываются:
			// это шаблонная строка DOM (hidden-див data-repeater-template
			// сабмитится вместе с формой) и «добавил-и-не-заполнил». Без этого
			// пустые строки накапливаются в опции при каждом сохранении.
			if ( $this->is_default_row( $normalized_row ) ) {
				continue;
			}

			$rows[] = $normalized_row;
		}

		if ( null !== $this->max_rows ) {
			$rows = array_slice( $rows, 0, $this->max_rows );
		}

		return $rows;
	}


	/**
	 * Все ли поля строки равны своим дефолтам (кандидат на отбрасывание).
	 *
	 * @param array<string, mixed> $row Нормализованная строка.
	 */
	protected function is_default_row( array $row ): bool {

		foreach ( $this->fields as $field_id => $field_object ) {
			if ( ! is_object( $field_object ) || ! method_exists( $field_object, 'get_default' ) ) {
				continue;
			}

			$default = $field_object->get_default();
			$value   = $row[ $field_id ] ?? null;

			if ( is_bool( $default ) ? (bool) $value !== $default : (string) $value !== (string) $default ) {
				return false;
			}
		}

		return true;
	}


	/**
	 * Рендерит HTML одной строки репитера.
	 *
	 * @param  mixed                    $row       Значения строки.
	 * @param  int|string               $row_index Индекс строки или плейсхолдер шаблона ('__INDEX__').
	 * @param  \Art\Settings\Renderers\PageRenderer $renderer Рендерер.
	 * @return string
	 */
	public function render_row( mixed $row, mixed $row_index, PageRenderer $renderer ): string {

		$this->set_renderer( $renderer );

		ob_start();
		$this->renderer->render_template( 'fields/repeater-row.php', [
			'field'     => $this,
			'row'       => is_array( $row ) ? $row : $this->get_empty_row(),
			'row_index' => $row_index,
			'renderer'  => $renderer,
		] );

		return (string) ob_get_clean();
	}


	/**
	 * Рендерит шаблонную строку (data-repeater-template) с disabled-полями.
	 *
	 * Поля шаблона выключены: hidden-див шаблона сабмитится вместе с формой,
	 * и без disabled его пустые значения уходили в POST при каждом сохранении
	 * (накопление пустых строк в опции — см. is_default_row() в sanitize).
	 *
	 * @param  mixed                    $row       Значения строки (обычно пустой).
	 * @param  int|string               $row_index Плейсхолдер '__INDEX__'.
	 * @param  \Art\Settings\Renderers\PageRenderer $renderer Рендерер.
	 * @return string
	 */
	public function render_template_row( mixed $row, mixed $row_index, PageRenderer $renderer ): string {

		$this->set_renderer( $renderer );

		// Временно disable-им вложенные поля на время рендера шаблона.
		foreach ( $this->fields as $sub_field ) {
			if ( is_object( $sub_field ) && method_exists( $sub_field, 'set_attribute' ) ) {
				$sub_field->set_attribute( 'disabled', true );
			}
		}

		$html = $this->render_row( $row, $row_index, $renderer );
		// Снимаем disabled — поля нужны активными для реальных строк.
		foreach ( $this->fields as $sub_field ) {
			if ( is_object( $sub_field ) && method_exists( $sub_field, 'set_attribute' ) ) {
				$sub_field->set_attribute( 'disabled', null );
			}
		}

		return $html;
	}


	/**
	 * Строка со значениями по умолчанию вложенных полей.
	 *
	 * @return array<string, mixed>
	 */
	public function get_empty_row(): array {

		$row = [];

		foreach ( $this->fields as $field_id => $field_object ) {
			if ( is_object( $field_object ) && method_exists( $field_object, 'get_default' ) ) {
				$row[ $field_id ] = $field_object->get_default();
			}
		}

		return $row;
	}
}
