<?php

namespace Art\Settings;

use Art\Settings\Repositories\SettingsRepository;
use Art\Settings\Renderers\PageRenderer;
use JetBrains\PhpStorm\NoReturn;

class SettingsManager {

	protected array $config;

	protected SettingsRepository $repository;

	protected PageRenderer $renderer;


	public function __construct( array $config ) {

		$this->config     = $config;
		$this->repository = new SettingsRepository( $this->config['option_key'] ?? 'art_settings' );
		$this->renderer   = new PageRenderer( $this->config, $this->repository );
	}


	public function init(): void {

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_menu', function (): void {

			$this->apply_position( $this->config['menu'] ?? [] );
		}, PHP_INT_MAX );
		add_filter( 'admin_body_class', [ $this, 'admin_body_class' ] );
		add_action( 'admin_init', [ $this, 'handle_action' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'register_assets' ], 0 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		if ( true === ( $this->config['htmx'] ?? false ) ) {
			$handler = new \Art\Settings\Services\HtmxHandler( $this->config );
			$handler->register();
		}

		if ( $this->is_transfer_enabled() ) {
			( new \Art\Settings\Transfer\TransferAdmin( $this ) )->register();
		}
	}


	public function get_config(): array {

		return $this->config;
	}


	public function get_repository(): SettingsRepository {

		return $this->repository;
	}


	public function get_option_key(): string {

		return (string) ( $this->config['option_key'] ?? 'art_settings' );
	}


	/**
	 * Вкладка «Экспорт/Импорт» подключается только opt-in флагом
	 * 'transfer' => true в конфиге настроек плагина.
	 */
	public function is_transfer_enabled(): bool {

		return true === ( $this->config['transfer'] ?? false );
	}


	/**
	 * @return list<string>
	 */
	public function get_transfer_exclude(): array {

		$exclude = $this->config['transfer_exclude'] ?? [];

		if ( ! is_array( $exclude ) ) {
			return [];
		}

		$ids = [];

		foreach ( $exclude as $id ) {
			if ( is_scalar( $id ) && '' !== (string) $id ) {
				$ids[] = (string) $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}


	/**
	 * Слаг плагина для конверта Transfer: из 'plugin', фолбэк —
	 * basename каталога plugin_file/plugin_dir, иначе option_key.
	 */
	public function get_plugin_slug(): string {

		$plugin = $this->config['plugin'] ?? '';

		if ( is_string( $plugin ) && '' !== trim( $plugin ) ) {
			return trim( $plugin );
		}

		$plugin_file = $this->config['plugin_file'] ?? '';
		if ( is_string( $plugin_file ) && '' !== $plugin_file ) {
			return basename( dirname( $plugin_file ) );
		}

		$plugin_dir = $this->config['plugin_dir'] ?? '';
		if ( is_string( $plugin_dir ) && '' !== $plugin_dir ) {
			return basename( rtrim( $plugin_dir, '/\\' ) );
		}

		return $this->get_option_key();
	}


	public function register_menu(): void {

		$menu = $this->config['menu'] ?? [];

		if ( empty( $menu['menu_slug'] ) ) {
			return;
		}

		$position = $this->get_registration_position( $menu['position'] ?? null );

		$normalized_tabs = $this->get_normalized_tabs();

		if ( ! empty( $menu['parent_slug'] ) ) {
			add_submenu_page(
				$menu['parent_slug'],
				$menu['page_title'] ?? 'Настройки',
				$menu['menu_title'] ?? 'Настройки',
				$menu['capability'] ?? 'manage_options',
				$menu['menu_slug'],
				fn() => $this->renderer->render( $normalized_tabs ),
				$position
			);
		} else {
			add_menu_page(
				$menu['page_title'] ?? 'Настройки',
				$menu['menu_title'] ?? 'Настройки',
				$menu['capability'] ?? 'manage_options',
				$menu['menu_slug'],
				fn() => $this->renderer->render( $normalized_tabs ),
				$menu['icon'] ?? 'dashicons-admin-generic',
				$position
			);
		}
	}


	/**
	 * Нормализует position из конфига для передачи в add_submenu_page/add_menu_page.
	 *
	 * WP требует числа; строки ('first'/'last') в UUID не годятся и вызывают _doing_it_wrong.
	 */
	protected function get_registration_position( mixed $position ): int|float|null {

		return is_numeric( $position ) ? $position : null;
	}


	/**
	 * Гарантированная позиция подменю после всех регистраций на admin_menu.
	 *
	 * Вызывается на хуке admin_menu с приоритетом PHP_INT_MAX. Конвенция:
	 * - 'first'  — в начало;
	 * - 'last'   — в конец (переживает подменю, добавленные позже);
	 * - int ≥ 0  — на конкретный индекс (array_splice);
	 * - null/отсутствует — без изменений.
	 */
	protected function apply_position( array $menu ): void {

		if ( empty( $menu['parent_slug'] ) || ! isset( $menu['position'] ) ) {
			return;
		}

		$slug     = $menu['menu_slug'];
		$position = $menu['position'];

		if ( 'first' === $position ) {
			$this->move_submenu_first( $menu['parent_slug'], $slug );
		} elseif ( 'last' === $position ) {
			$this->move_submenu_last( $menu['parent_slug'], $slug );
		} elseif ( is_int( $position ) ) {
			$this->move_submenu_at( $menu['parent_slug'], $slug, $position );
		}
	}


	/**
	 * Перемещает пункт подменю в конец массива $submenu.
	 */
	protected function move_submenu_last( string $parent_slug, string $menu_slug ): void {

		global $submenu;

		$item = $this->extract_submenu_item( $parent_slug, $menu_slug );

		if ( null === $item ) {
			return;
		}

		$submenu[ $parent_slug ][] = $item;
	}


	/**
	 * Перемещает пункт подменю в начало массива $submenu.
	 */
	protected function move_submenu_first( string $parent_slug, string $menu_slug ): void {

		global $submenu;

		$item = $this->extract_submenu_item( $parent_slug, $menu_slug );

		if ( null === $item ) {
			return;
		}

		array_unshift( $submenu[ $parent_slug ], $item );
	}


	/**
	 * Перемещает пункт подменю на конкретный индекс $submenu.
	 */
	protected function move_submenu_at( string $parent_slug, string $menu_slug, int $index ): void {

		global $submenu;

		$item = $this->extract_submenu_item( $parent_slug, $menu_slug );

		if ( null === $item ) {
			return;
		}

		$index       = max( 0, min( $index, count( $submenu[ $parent_slug ] ) ) );
		$submenu[ $parent_slug ] = array_merge(
			array_slice( $submenu[ $parent_slug ], 0, $index ),
			[ $item ],
			array_slice( $submenu[ $parent_slug ], $index )
		);
	}


	/**
	 * Ищет пункт подменю по slug и вынимает его из массива $submenu.
	 *
	 * @return array{0?:string,1?:string,2?:string}|null
	 */
	protected function extract_submenu_item( string $parent_slug, string $menu_slug ): ?array {

		global $submenu;

		if ( empty( $submenu[ $parent_slug ] ) || ! is_array( $submenu[ $parent_slug ] ) ) {
			return null;
		}

		foreach ( $submenu[ $parent_slug ] as $key => $item ) {
			if ( ! is_array( $item ) || ( $item[2] ?? '' ) !== $menu_slug ) {
				continue;
			}

			unset( $submenu[ $parent_slug ][ $key ] );

			return $item;
		}

		return null;
	}


	public function handle_action(): void {

		$menu_slug = $this->config['menu']['menu_slug'] ?? '';

		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== $menu_slug ) {
			return;
		}

		$nonce_action = $this->config['nonce_action'] ?? ( 'art_settings_save_' . $menu_slug );
		$nonce_name   = $this->config['nonce_name'] ?? '_art_nonce';

		if ( ! isset( $_POST[ $nonce_name ] ) || ! wp_verify_nonce( $_POST[ $nonce_name ], $nonce_action ) ) {
			return;
		}

		if ( ! current_user_can( $this->config['menu']['capability'] ?? 'manage_options' ) ) {
			wp_die( esc_html__( 'У вас недостаточно прав для изменения настроек.', 'art-settings' ) );
		}

		$current_tab = sanitize_text_field( $_POST['current_tab'] ?? '' );
		$action      = sanitize_text_field( $_POST['art_settings_action'] ?? 'save' );

		if ( 'reset' === $action ) {
			$this->process_reset( $menu_slug, $current_tab );
		} else {
			$this->process_update( $menu_slug, $current_tab );
		}
	}


	/**
	 * Обработка сохранения настроек
	 */
	#[NoReturn]
	protected function process_update( string $menu_slug, string $current_tab ): void {

		$settings = $this->repository->get();

		foreach ( $this->get_registered_fields() as $field_id => $field_object ) {
			if ( $field_object instanceof \Art\Settings\Fields\Button ) {
				continue;
			}

			$is_in_post = array_key_exists( $field_id, $_POST );
			$is_boolean = $field_object instanceof \Art\Settings\Fields\Checkbox
			              || $field_object instanceof \Art\Settings\Fields\Toggle;

			if ( $is_in_post || $is_boolean ) {
				$raw_value             = $_POST[ $field_id ] ?? null;
				$settings[ $field_id ] = $field_object->sanitize( $raw_value );
			}
		}

		$this->repository->update( $settings );

		$this->redirect( $menu_slug, $current_tab, 'settings-updated' );
	}


	/**
	 * Обработка сброса всех настроек
	 */
	#[NoReturn]
	protected function process_reset( string $menu_slug, string $current_tab ): void {

		$this->repository->reset();

		$this->redirect( $menu_slug, $current_tab, 'settings-reset' );
	}


	/**
	 * Вспомогательный редирект с флагом статуса
	 */
	#[NoReturn]
	protected function redirect( string $menu_slug, string $current_tab, string $status_flag ): void {

		$redirect_url = add_query_arg(
			[
				'page'       => $menu_slug,
				'tab'        => $current_tab,
				$status_flag => 'true',
			],
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}


	/**
	 * Регистрация общих ассетов либы на всех админ-страницах.
	 *
	 * Приоритет 0 — раньше enqueue-колбеков потребителей на том же хуке. Хендлы без суффикса
	 * menu_slug — единый источник: копия либы, из которой загружен сам класс (PHP подключает
	 * класс один раз, поэтому URL совпадает с кодом, который рендерит UI). Плагины подключают
	 * хендлы при необходимости: wp_enqueue_style( 'ast-dashboard-style' ) и т.д. — в том числе
	 * на собственных админ-страницах вне art/settings.
	 */
	public function register_assets(): void {

		$base_dir = $this->get_self_root();

		if ( defined( 'WP_CONTENT_DIR' ) && ! str_starts_with( $base_dir, $this->normalize_dir( (string) WP_CONTENT_DIR ) ) ) {
			return;
		}

		$base_url = $this->get_assets_base_url( $base_dir );

		$assets = [
			'ast-admin-style'     => [
				'type'      => 'style',
				'rel_path'  => 'css/ast-admin-style.css',
				'deps'      => [],
				'in_footer' => false,
			],
			'ast-dashboard-style' => [
				'type'      => 'style',
				'rel_path'  => 'css/ast-dashboard-style.css',
				'deps'      => [],
				'in_footer' => false,
			],
			'ast-admin-script'    => [
				'type'      => 'script',
				'rel_path'  => 'js/ast-admin-script.js',
				'deps'      => [ 'jquery' ],
				'in_footer' => true,
			],
			'ast-admin-htmx'      => [
				'type'      => 'script',
				'rel_path'  => 'js/ast-admin-htmx.js',
				'deps'      => [],
				'in_footer' => true,
			],
		];

		foreach ( $assets as $handle => $asset ) {
			$is_registered = 'style' === $asset['type']
				? wp_style_is( $handle, 'registered' )
				: wp_script_is( $handle, 'registered' );

			if ( $is_registered ) {
				continue;
			}

			$resolved = $this->resolve_asset_file( $base_dir, $asset['rel_path'] );

			if ( null === $resolved ) {
				continue;
			}

			$file_url = $base_url . $resolved['rel'];

			if ( 'style' === $asset['type'] ) {
				wp_register_style( $handle, $file_url, $asset['deps'], $resolved['version'] );
			} else {
				wp_register_script( $handle, $file_url, $asset['deps'], $resolved['version'], $asset['in_footer'] );
			}
		}
	}


	public function enqueue_assets( string $hook_suffix ): void {

		if ( ! $this->is_settings_hook( $hook_suffix ) ) {
			return;
		}

		// Dashboard-блоки ui-kit (ast__*) нужны и хрому либы (skeleton, notice), и шаблонам
		// потребителя. Потребители, собирающие dashboard-SCSS в собственный admin-style,
		// отключают через 'dashboard_style' => false.
		if ( false !== ( $this->config['dashboard_style'] ?? true ) ) {
			wp_enqueue_style( 'ast-dashboard-style' );
		}

		$base_dir = $this->get_library_root();
		$base_url = $this->get_assets_base_url( $base_dir );

		$assets = [
			'style'  => [
				'handle'    => $this->get_asset_handle( 'ast-admin-style' ),
				'rel_path'  => 'css/ast-admin-style.min.css',
				'deps'      => [],
				'in_footer' => false,
			],
			'script' => [
				'handle'    => $this->get_asset_handle( 'ast-admin-script' ),
				'rel_path'  => 'js/ast-admin-script.min.js',
				'deps'      => [ 'jquery' ],
				'in_footer' => true,
			],
		];

		if ( true === ( $this->config['htmx'] ?? false ) ) {
			$assets['htmx'] = [
				'handle'    => $this->get_asset_handle( 'ast-admin-htmx' ),
				'rel_path'  => 'js/ast-admin-htmx.min.js',
				'deps'      => [],
				'in_footer' => true,
			];
		}

		foreach ( $assets as $type => $asset ) {
			$file_path = $base_dir . '/assets/' . $asset['rel_path'];
			$version   = file_exists( $file_path ) ? (string) filemtime( $file_path ) : '1.0.0';
			$file_url  = $base_url . $asset['rel_path'];

			if ( 'style' === $type ) {
				wp_enqueue_style( $asset['handle'], $file_url, $asset['deps'], $version );
			} else {
				wp_enqueue_script( $asset['handle'], $file_url, $asset['deps'], $version, $asset['in_footer'] );
			}
		}
	}


	/**
	 * Корень art/settings у плагина-потребителя, а не у первого загруженного classmap.
	 *
	 * PHP подключает класс один раз. __DIR__ тогда указывает на vendor другого плагина
	 * (например skl-promotion), даже если страница настроек у skl-dedup-scan.
	 */
	protected function is_settings_hook( string $hook_suffix ): bool {

		$menu_slug = $this->config['menu']['menu_slug'] ?? '';

		if ( ! is_string( $menu_slug ) || '' === $menu_slug ) {
			return false;
		}

		return str_ends_with( $hook_suffix, '_page_' . $menu_slug );
	}


	/**
	 * URL-адресуемый корень копии либы, из которой загружен сам класс SettingsManager.
	 *
	 * Класс загружен один раз, и зарегистрированные хендлы должны указывать на ассеты той же
	 * копии, чей PHP-код рендерит UI. __DIR__ резолвится в реальный путь и в dev-среде
	 * (junction vendor/art/settings → внешний клон) оказывается вне wp-content, поэтому сначала
	 * ищем кандидата из get_library_root_candidates() с тем же realpath — его строковый путь
	 * остаётся внутри wp-content и дает корректный URL.
	 */
	protected function get_self_root(): string {

		$self = $this->normalize_dir( dirname( __DIR__, 2 ) );

		foreach ( $this->get_library_root_candidates() as $candidate ) {
			if ( is_dir( $candidate . '/assets' ) && realpath( $candidate ) === realpath( $self ) ) {
				return $this->normalize_dir( $candidate );
			}
		}

		return $self;
	}


	/**
	 * Предпочитает min-версию ассета, при отсутствии — канонический файл.
	 *
	 * @return array{rel:string, version:string}|null
	 */
	protected function resolve_asset_file( string $base_dir, string $rel_path ): ?array {

		$dot = strrpos( $rel_path, '.' );

		if ( false === $dot ) {
			return null;
		}

		$assets_dir = $base_dir . '/assets/';
		$min_rel    = substr( $rel_path, 0, $dot ) . '.min' . substr( $rel_path, $dot );

		foreach ( [ $min_rel, $rel_path ] as $candidate ) {
			if ( file_exists( $assets_dir . $candidate ) ) {
				return [
					'rel'     => $candidate,
					'version' => (string) filemtime( $assets_dir . $candidate ),
				];
			}
		}

		return null;
	}


	protected function get_library_root(): string {

		$configured = $this->config['assets_dir'] ?? '';

		if ( is_string( $configured ) && '' !== $configured ) {
			return $this->normalize_dir( $configured );
		}

		foreach ( $this->get_library_root_candidates() as $candidate ) {
			if ( is_dir( $candidate . '/assets' ) ) {
				return $candidate;
			}
		}

		return $this->normalize_dir( dirname( __DIR__, 2 ) );
	}


	/**
	 * @return list<string>
	 */
	protected function get_library_root_candidates(): array {

		$candidates = [];

		$plugin_file = $this->config['plugin_file'] ?? '';
		if ( is_string( $plugin_file ) && '' !== $plugin_file ) {
			$candidates[] = $this->normalize_dir( dirname( $plugin_file ) . '/vendor/art/settings' );
		}

		$plugin_dir = $this->config['plugin_dir'] ?? '';
		if ( is_string( $plugin_dir ) && '' !== $plugin_dir ) {
			$candidates[] = $this->normalize_dir( rtrim( $plugin_dir, '/\\' ) . '/vendor/art/settings' );
		}

		$template_path = $this->config['template_path'] ?? '';
		if ( ! is_string( $template_path ) || '' === $template_path ) {
			return array_values( array_unique( $candidates ) );
		}

		$dir = $this->normalize_dir( $template_path );
		for ( $i = 0; $i < 6; $i++ ) {
			$candidates[] = $this->normalize_dir( $dir . '/vendor/art/settings' );
			$parent       = dirname( $dir );
			if ( $parent === $dir ) {
				break;
			}
			$dir = $parent;
		}

		return array_values( array_unique( $candidates ) );
	}


	protected function get_assets_base_url( string $library_root ): string {

		$configured = $this->config['assets_url'] ?? '';
		if ( is_string( $configured ) && '' !== $configured ) {
			return rtrim( $configured, '/' ) . '/';
		}

		$normalized_root = $this->normalize_dir( $library_root );
		$content_dir     = $this->normalize_dir( (string) WP_CONTENT_DIR );

		if ( str_starts_with( $normalized_root, $content_dir ) ) {
			$relative = substr( $normalized_root, strlen( $content_dir ) );

			return content_url( $relative ) . '/assets/';
		}

		return content_url( str_replace( $content_dir, '', $normalized_root ) ) . '/assets/';
	}


	protected function get_asset_handle( string $base_handle ): string {

		$slug = (string) ( $this->config['menu']['menu_slug'] ?? $this->config['option_key'] ?? '' );
		$slug = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $slug ) );

		if ( '' === $slug ) {
			return $base_handle;
		}

		return $base_handle . '-' . $slug;
	}


	protected function normalize_dir( string $path ): string {

		$path = str_replace( '\\', '/', $path );

		if ( function_exists( 'wp_normalize_path' ) ) {
			$path = wp_normalize_path( $path );
		}

		return rtrim( $path, '/' );
	}


	public function admin_body_class( $body_class ): string {

		$menu_slug = $this->config['menu']['menu_slug'] ?? '';
		$screen    = get_current_screen();

		if ( ! $screen ) {
			return $body_class;
		}

		$is_our_page = str_ends_with( $screen->id, '_page_' . $menu_slug ) || $screen->id === 'toplevel_page_' . $menu_slug;

		if ( ! $is_our_page ) {
			return $body_class;
		}

		$body_class .= ' ast';

		return $body_class;
	}


	/**
	 * Нормализация табов: приводит классы табов и массивы к единому виду
	 */
	public function get_normalized_tabs(): array {

		$normalized = [];

		foreach ( $this->config['tabs'] ?? [] as $slug => $tab_item ) {
			if ( is_object( $tab_item ) && method_exists( $tab_item, 'get_sections' ) ) {
				$label       = method_exists( $tab_item, 'get_label' ) ? $tab_item->get_label() : $slug;
				$sections    = $tab_item->get_sections();
				$save_button = method_exists( $tab_item, 'has_save_button' ) ? $tab_item->has_save_button() : true;
			} else {
				$label       = $tab_item['label'] ?? $slug;
				$sections    = $tab_item['sections'] ?? [];
				$save_button = $tab_item['save_button'] ?? true;
			}

			foreach ( $sections as $section_key => &$section ) {
				foreach ( $section['fields'] ?? [] as $field_id => $field_object ) {
					if ( is_object( $field_object ) && method_exists( $field_object, 'set_id' ) ) {
						$field_object->set_id( (string) $field_id );
					}
				}
			}

			$normalized[ $slug ] = [
				'label'       => $label,
				'save_button' => (bool) $save_button,
				'sections'    => $sections,
			];
		}

		if ( $this->is_transfer_enabled() && ! isset( $normalized['transfer'] ) ) {
			$normalized['transfer'] = [
				'label'       => 'Экспорт/Импорт',
				'save_button' => false,
				'sections'    => [
					'transfer' => [
						'title'         => 'Экспорт и импорт настроек',
						'description'   => 'Скачайте настройки в JSON и перенесите их на другой сайт сети.',
						'callback'      => [ $this, 'render_transfer_section' ],
						'template_path' => '',
					],
				],
			];
		}

		return $normalized;
	}


	/**
	 * Callback секции вкладки «Экспорт/Импорт».
	 *
	 * @param array<string, mixed>                  $section     Описание секции.
	 * @param array<string, mixed>                  $saved_data  Текущие настройки.
	 * @param \Art\Settings\Renderers\PageRenderer|null $renderer Рендерер.
	 */
	public function render_transfer_section( array $section, array $saved_data, ?PageRenderer $renderer = null ): void {

		$tab = new \Art\Settings\Transfer\TransferTab( $this );
		$tab->render( $renderer ?? $this->renderer );
	}


	/**
	 * Возвращает плоский список полей для цикла сохранения
	 *
	 * @return array<string, \Art\Settings\Fields\Field>
	 */
	public function get_registered_fields(): array {

		$fields = [];

		foreach ( $this->get_normalized_tabs() as $tab ) {
			foreach ( $tab['sections'] ?? [] as $section ) {
				foreach ( $section['fields'] ?? [] as $field_id => $field_object ) {
					if ( is_object( $field_object ) ) {
						$fields[ $field_id ] = $field_object;
					}
				}
			}
		}

		return $fields;
	}
}
