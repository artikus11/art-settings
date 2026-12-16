<?php

namespace Art\Settings;

/**
 * Группа top-level меню в админке: общая точка входа для набора плагинов-членов.
 *
 * Механика перенесена из skl-payment-paymentsgate-hub (HubsSection) в либу как
 * универсальный каркас, без хаб-специфики:
 *
 * - Любой плагин-член на plugins_loaded вызывает MenuGroup::create() со своим
 *   конфигом группы и MenuGroup::add_member() со своими метаданными.
 * - Первый create() регистрирует колбеки admin_menu (priority 5 — до добавления
 *   подменю членами на приоритетах 10+) и admin_enqueue_scripts.
 * - add_section_menu() — fail-open: нет зарегистрированных членов — раздел не
 *   создаётся.
 * - Лендинг «Обзор» строит карточки из ФАКТИЧЕСКИХ подменю раздела
 *   (global $submenu) — показываются только реально активные члены; метаданные
 *   add_member() дополняют карточку описанием.
 * - Подменю своего раздела каждый член добавляет сам (SettingsManager
 *   menu.parent_slug = слаг группы или add_submenu_page).
 * - Позиция раздела относительно якоря (anchor) — канонический WP-механизм
 *   custom_menu_order + menu_order. Якорь не задан или не найден — порядок
 *   других пунктов не трогается.
 */
class MenuGroup {

	/**
	 * Экземпляры групп по menu_slug (первый create() регистрирует хуки).
	 *
	 * @var array<string, self>
	 */
	protected static array $instances = [];

	protected string $menu_title;

	protected string $menu_slug;

	protected string $capability;

	protected string $icon;

	/**
	 * null — WP-дефолтная позиция top-level меню.
	 */
	protected ?int $position;

	/**
	 * Слаг top-level меню-якоря; '' — без реордера.
	 */
	protected string $anchor;

	protected string $description;

	/**
	 * Метаданные членов (заполняется add_member() из плагинов-членов).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $members = [];


	public static function create( array $config ): self {

		$slug = (string) ( $config['menu_slug'] ?? '' );

		if ( '' === $slug ) {
			static::error_log( 'create: пустой menu_slug — раздел не будет создан' );

			return new self( $config );
		}

		// Один экземпляр (и один комплект хуков) на слаг: повторные create()
		// других плагинов-членов возвращают ту же группу.
		if ( isset( static::$instances[ $slug ] ) ) {
			return static::$instances[ $slug ];
		}

		$instance = new self( $config );
		static::$instances[ $slug ] = $instance;

		if ( false === has_action( 'admin_menu', [ $instance, 'add_section_menu' ] ) ) {
			add_action( 'admin_menu', [ $instance, 'add_section_menu' ], 5 );
		}

		if ( false === has_action( 'admin_enqueue_scripts', [ $instance, 'enqueue_overview_assets' ] ) ) {
			add_action( 'admin_enqueue_scripts', [ $instance, 'enqueue_overview_assets' ] );
		}

		return $instance;
	}


	public function __construct( array $config ) {

		$this->menu_title  = (string) ( $config['menu_title'] ?? '' );
		$this->menu_slug   = (string) ( $config['menu_slug'] ?? '' );
		$this->capability  = (string) ( $config['capability'] ?? 'manage_options' );
		$this->icon        = (string) ( $config['icon'] ?? 'dashicons-menu-alt' );
		$this->position    = isset( $config['position'] ) && is_numeric( $config['position'] )
			? (int) $config['position']
			: null;
		$this->anchor      = (string) ( $config['anchor'] ?? '' );
		$this->description = (string) ( $config['description'] ?? '' );
	}


	/**
	 * Метаданные члена группы (menu_title, menu_slug, description).
	 */
	public function add_member( array $item ): self {

		$slug = (string) ( $item['menu_slug'] ?? '' );

		if ( '' === $slug ) {
			return $this;
		}

		foreach ( $this->members as $member ) {
			if ( ( $member['menu_slug'] ?? '' ) === $slug ) {
				return $this;
			}
		}

		$this->members[] = $item;

		return $this;
	}


	public function get_menu_slug(): string {

		return $this->menu_slug;
	}


	/**
	 * Метаданные членов (для тестов и потребителей).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function members(): array {

		return $this->members;
	}


	/**
	 * Сброс реестра экземпляров и членов (только для тестов).
	 */
	public static function reset_for_tests(): void {

		static::$instances = [];
	}


	/**
	 * Топ-меню группы + лендинг «Обзор». fail-open: нет членов — нет раздела.
	 *
	 * Слаг top-level меню — menu_slug группы: parent_slug подменю членов
	 * должен совпадать с ним. Лендинг «Обзор» — первая запись подменю с тем же
	 * слагом (канон WP: страница top-level меню = первая запись $submenu).
	 */
	public function add_section_menu(): void {

		if ( empty( $this->members ) ) {
			return;
		}

		add_menu_page(
			$this->menu_title,
			$this->menu_title,
			$this->capability,
			$this->menu_slug,
			[ $this, 'render_overview' ],
			$this->icon,
			$this->position
		);

		add_submenu_page(
			$this->menu_slug,
			'Обзор',
			'Обзор',
			$this->capability,
			$this->menu_slug,
			[ $this, 'render_overview' ]
		);

		if ( '' !== $this->anchor ) {
			add_filter( 'custom_menu_order', '__return_true' );
			add_filter( 'menu_order', [ $this, 'reorder_after' ] );
		}
	}


	/**
	 * Порядок меню: раздел сразу после якоря (anchor).
	 *
	 * $order — полный список слагов top-level меню в текущем порядке. Якорь
	 * или раздел отсутствуют (нет на этом сайте) либо раздел уже стоит раньше —
	 * порядок не трогаем.
	 *
	 * @param array<int, string> $order
	 * @return array<int, string>
	 */
	public function reorder_after( array $order ): array {

		$anchor_key  = array_search( $this->anchor, $order, true );
		$section_key = array_search( $this->menu_slug, $order, true );

		if ( false === $anchor_key || false === $section_key || $section_key <= $anchor_key ) {
			return $order;
		}

		unset( $order[ $section_key ] );

		array_splice( $order, $anchor_key + 1, 0, [ $this->menu_slug ] );

		return $order;
	}


	/**
	 * Стили лендинга «Обзор» — dashboard-блоки либы (карточки в
	 * dashboard/menu-group/_cards.scss → ast-dashboard-style).
	 *
	 * Хендл ast-dashboard-style регистрирует SettingsManager::register_assets()
	 * (priority 0) на любом сайте с art/settings-плагином. Если на сайте нет ни
	 * одного SettingsManager — fallback: регистрация по ассетам копии либы,
	 * из которой загружен класс (только когда корень внутри wp-content;
	 * в dev-junction вне wp-content ассеты либы не URL-адресуемы).
	 */
	public function enqueue_overview_assets( string $hook_suffix ): void {

		if ( ! str_ends_with( $hook_suffix, '_page_' . $this->menu_slug ) ) {
			return;
		}

		if ( wp_style_is( 'ast-dashboard-style', 'registered' ) ) {
			wp_enqueue_style( 'ast-dashboard-style' );

			return;
		}

		$root     = $this->normalize_dir( dirname( __DIR__, 2 ) );
		$content  = $this->normalize_dir( (string) WP_CONTENT_DIR );
		$rel_path = 'css/ast-dashboard-style.css';

		if ( '' !== $content && str_starts_with( $root, $content ) && file_exists( $root . '/assets/' . $rel_path ) ) {
			$url = content_url( substr( $root, strlen( $content ) ) ) . '/assets/' . $rel_path;

			wp_register_style( 'ast-dashboard-style', $url, [], (string) filemtime( $root . '/assets/' . $rel_path ) );
			wp_enqueue_style( 'ast-dashboard-style' );
		}
	}


	/**
	 * Лендинг «Обзор»: карточки членов с переходом к их страницам.
	 */
	public function render_overview(): void {

		$cards = $this->cards();
		?>
		<div class="wrap menu-group-overview">
			<h1><?php echo esc_html( $this->menu_title ); ?></h1>

			<?php if ( '' !== $this->description ) : ?>
				<p class="description">
					<?php echo esc_html( $this->description ); ?>
				</p>
			<?php endif; ?>

			<?php if ( empty( $cards ) ) : ?>
				<div class="notice notice-info"><p><?php echo esc_html( 'Активных членов раздела нет.' ); ?></p></div>
			<?php else : ?>
				<div class="menu-group-cards">
					<?php foreach ( $cards as $card ) : ?>
						<div class="menu-group-card postbox">
							<h2 class="menu-group-card-title"><?php echo esc_html( $card['title'] ); ?></h2>
							<div class="inside">
								<?php if ( '' !== $card['description'] ) : ?>
									<p><?php echo esc_html( $card['description'] ); ?></p>
								<?php endif; ?>
								<p>
									<a class="button button-primary" href="<?php echo esc_url( $card['url'] ); ?>">
										<?php echo esc_html( 'Открыть настройки' ); ?>
									</a>
								</p>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}


	/**
	 * Карточки лендинга. Источник — фактические подменю группы
	 * (global $submenu[menu_slug]): только реально активные члены. Метаданные
	 * members дополняют карточку описанием. Страница «Обзор» (слаг top-level)
	 * в карточки не попадает.
	 *
	 * @return array<int, array{title:string, description:string, slug:string, url:string}>
	 */
	protected function cards(): array {

		$submenu = $GLOBALS['submenu'][ $this->menu_slug ] ?? [];

		$cards = [];

		foreach ( $submenu as $entry ) {
			$slug = (string) ( $entry[2] ?? '' );

			if ( '' === $slug || $this->menu_slug === $slug ) {
				continue;
			}

			$meta = $this->meta_by_slug( $slug );

			$cards[] = [
				'title'       => (string) ( $meta['menu_title'] ?? $entry[0] ?? '' ),
				'description' => (string) ( $meta['description'] ?? '' ),
				'slug'        => $slug,
				'url'         => add_query_arg( [ 'page' => $slug ], admin_url( 'admin.php' ) ),
			];
		}

		return $cards;
	}


	/**
	 * Метаданные члена по menu_slug.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function meta_by_slug( string $slug ): ?array {

		foreach ( $this->members as $member ) {
			if ( ( $member['menu_slug'] ?? '' ) === $slug ) {
				return $member;
			}
		}

		return null;
	}


	/**
	 * Логирование ошибок (либа не зависит от art/lib-tools).
	 */
	protected static function error_log( string $message ): void {

		error_log( sprintf( '[MenuGroup] [ERROR] %s', $message ) );
	}


	protected function normalize_dir( string $path ): string {

		$path = str_replace( '\\', '/', $path );

		if ( function_exists( 'wp_normalize_path' ) ) {
			$path = wp_normalize_path( $path );
		}

		return rtrim( $path, '/' );
	}
}
