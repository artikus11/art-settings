# Art Settings Component

Легковесная OOP-библиотека для быстрого создания страниц настроек в WordPress с поддержкой табов, секций, встроенной
валидацией и кастомизацией шаблонов.

## Возможности

* Поддержка двух форматов инициализации: **массивы (Array-driven)** и **объекты (DTO/OOP)**.
* Автоматическая обработка nonces, сохранения данных (`SettingsRepository`) и вывода уведомлений.
* Гибкий рендеринг: переопределение шаблонов через конфиг или WP-фильтры.
* Простая масштабируемость: создание собственных типов полей и секций.

---

## Установка (Установка через Composer из GitHub)

Добавьте репозиторий библиотеки в ваш `composer.json` и укажите зависимость:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "https://github.com/artikus11/art-settings.git"
    }
  ],
  "require": {
    "art/settings": "^1.0"
  }
}

```

Версия пакета берётся из git-тега, не из поля `"version"` в `composer.json`. Constraint `^1.0` пускает 1.x, мажор режет.

Затем выполните установку:

```bash
composer update art/settings

```

---

## Инициализация

### 1. Инициализация через массивы (Array Config)

Быстрый способ описать всю структуру настроек в виде одного конфигурационного массива.

```php
use Art\Settings\SettingsManager;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Checkbox;

add_action( 'plugins_loaded', function() {
    $config = [
        'option_key' => 'my_plugin_options',
        'menu'       => [
            'page_title'  => 'Настройки плагина',
            'menu_title'  => 'Мой Плагин',
            'menu_slug'   => 'my-plugin-settings',
            'capability'  => 'manage_options',
            'parent_slug' => 'options-general.php', // подменю в «Настройки»; без ключа — пункт верхнего уровня
            'position'    => 80, // опционально; для подменю — 7-й аргумент add_submenu_page (WP 5.3+)
            // 'position' => 'first' — пункт в начало списка подменю после регистрации;
            // 'position' => 'last'  — пункт в конец списка подменю (переживает поздние подменю);
            // 'position' => 80      — конкретный индекс вставки в конец хука admin_menu.
        ],
        'tabs' => [
            'general' => [
                'label'       => 'Основные',
                'save_button' => true,
                'sections'    => [
                    'main_section' => [
                        'title'       => 'Главные параметры',
                        'description' => 'Управление базовым функционалом.',
                        'fields'      => [
                            'api_key' => new Text( [
                                'label'       => 'API Ключ',
                                'description' => 'Введите ключ доступа.',
                                'default'     => '',
                            ] ),
                            'enable_cache' => new Checkbox( [
                                'label'   => 'Включить кеширование',
                                'default' => true,
                            ] ),
                        ],
                    ],
                ],
            ],
        ],
    ];

    $settings = new SettingsManager( $config );
    $settings->init();
} );

```

---

### 2. Инициализация через объекты (Object-Oriented)

Способ с четкой типизацией, автокомплитом в IDE и изолированным объявлением полей.

```php
use Art\Settings\SettingsManager;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Select;
use Art\Settings\Fields\Checkbox;

add_action( 'plugins_loaded', function() {
    $config = [
        'option_name' => 'my_plugin_options',
        'menu'        => [
            'page_title' => 'Настройки магазина',
            'menu_slug'  => 'shop-settings',
        ],
        'tabs' => [
            'general' => [
                'title'    => 'Общие',
                'sections' => [
                    'checkout' => [
                        'title'  => 'Оформление заказа',
                        'fields' => [
                            'currency' => new Select( [
                                'name'        => 'currency',
                                'label'       => 'Валюта по умолчанию',
                                'options'     => [
                                    'USD' => 'USD ($)',
                                    'EUR' => 'EUR (€)',
                                    'RUB' => 'RUB (₽)',
                                ],
                                'default'     => 'USD',
                            ] ),

                            'max_items' => new Text( [
                                'name'        => 'max_items',
                                'label'       => 'Лимит товаров в корзине',
                                'placeholder' => '10',
                            ] ),

                            'debug_mode' => new Checkbox( [
                                'name'  => 'debug_mode',
                                'label' => 'Включить режим отладки',
                            ] ),
                        ],
                    ],
                ],
            ],
        ],
    ];

    $manager = new SettingsManager( $config );
    $manager->init();
} );

```

### 3. Инициализация с объектами Табов

Если класс вклада реализует интерфейсы/методы get_sections (), get_label () и has_save_button (), SettingsManager
нормализует его автоматически.

```php
use Art\Settings\SettingsManager;
use Art\Settings\Fields\Select;

// Пример кастомного класса вкладки
class ShopTab {
    public function get_label(): string {
        return 'Магазин';
    }

    public function has_save_button(): bool {
        return true;
    }

    public function get_sections(): array {
        return [
            'checkout' => [
                'title'  => 'Оформление заказа',
                'fields' => [
                    'currency' => new Select( [
                        'label'   => 'Валюта по умолчанию',
                        'options' => [
                            'USD' => 'USD ($)',
                            'EUR' => 'EUR (€)',
                        ],
                        'default' => 'USD',
                    ] ),
                ],
            ],
        ];
    }
}

// Передача объекта вкладки в SettingsManager
add_action( 'plugins_loaded', function() {
    $config = [
        'option_key' => 'shop_plugin_options',
        'menu'       => [
            'page_title' => 'Настройки магазина',
            'menu_slug'  => 'shop-settings',
        ],
        'tabs' => [
            'shop_tab' => new ShopTab(),
        ],
    ];

    $manager = new SettingsManager( $config );
    $manager->init();
} );
```

## Поля библиотеки (Field Types)

Все поля наследуют `Art\Settings\Fields\Field` и принимают базовые аргументы `label`, `description`, `default`,
`attributes` (произвольные HTML-атрибуты: `placeholder`, `min`, `max`, `step`, `class` и т.д.).

### Text

```php
use Art\Settings\Fields\Text;

'api_key' => new Text( [
    'label'       => 'API Ключ',
    'description' => 'Введите ключ доступа.',
    'default'     => '',
    'attributes'  => [
        'placeholder' => 'sk-...',
        'class'       => 'regular-text',
    ],
] ),
```

### Textarea

```php
use Art\Settings\Fields\Textarea;

'about' => new Textarea( [
    'label'      => 'Описание',
    'default'    => '',
    'attributes' => [
        'rows' => 4,
        'cols' => 50,
    ],
] ),
```

### Number

```php
use Art\Settings\Fields\Number;

'batch_size' => new Number( [
    'label'      => 'Товаров за батч',
    'default'    => 500,
    'attributes' => [
        'min'  => 1,
        'max'  => 5000,
        'step' => 1,
    ],
] ),
```

### Select

```php
use Art\Settings\Fields\Select;

'currency' => new Select( [
    'label'   => 'Валюта',
    'options' => [
        'USD' => 'USD ($)',
        'EUR' => 'EUR (€)',
        'RUB' => 'RUB (₽)',
    ],
    'default' => 'USD',
] ),
```

### Radio

```php
use Art\Settings\Fields\Radio;

'layout' => new Radio( [
    'label'   => 'Раскладка',
    'options' => [
        'grid' => 'Сетка',
        'list' => 'Список',
    ],
    'default' => 'grid',
] ),
```

### Checkbox

```php
use Art\Settings\Fields\Checkbox;

'enable_cache' => new Checkbox( [
    'label'   => 'Включить кеширование',
    'default' => true,
] ),
```

### Toggle

Переключатель-слайдер (стили `.switch`).

```php
use Art\Settings\Fields\Toggle;

'cron_enabled' => new Toggle( [
    'label'   => 'Периодический запуск',
    'default' => false,
] ),
```

### ColorPicker

Использует встроенный интерфейс `wp-color-picker`, ассеты подключаются автоматически при рендере поля.

```php
use Art\Settings\Fields\ColorPicker;

'bg_color' => new ColorPicker( [
    'label'       => 'Цвет фона',
    'description' => 'Основной цвет фона для промо-блока.',
    'default'     => '#f3f4f6',
] ),
```

### Repeater

Повторяющиеся строки вложенных полей. Кнопка «Добавить» доступна сверху и снизу, строкам присваивается
`row_label` с порядковым номером. Под-поля раскладываются CSS Grid и переносятся на новые линии при нехватке ширины
(корректно работает даже в узкой ячейке `form-table`).

```php
use Art\Settings\Fields\Repeater;
use Art\Settings\Fields\Text;
use Art\Settings\Fields\Number;

'price_rules' => new Repeater( [
    'label'        => 'Правила цен',
    'row_label'    => 'Правило',
    'min_rows'     => 1,
    'max_rows'     => 10,
    'button_label' => 'Добавить правило',
    'fields'       => [
        'name'   => new Text( [ 'label' => 'Имя', 'default' => '' ] ),
        'amount' => new Number( [ 'label' => 'Сумма', 'default' => 0 ] ),
    ],
    'default' => [],
] ),
```

### Button

Кнопка-экшен с HTMX: отправляет `ast_action` в `admin-ajax` (`art_settings_htmx`), ответ `{ result: <mixed> }`
обрабатывается HTMX. Колбеки регистрируются в конфиге через `htmx_callbacks`.

```php
use Art\Settings\Fields\Button;

'sync_btn' => new Button( [
    'label'     => 'Запустить синхронизацию',
    'action'    => 'sync_now',
    'confirm'   => 'Запустить синхронизацию?',
    'css_class' => 'button-secondary',
] ),
```

Колбек в конфиге:

```php
'htmx_callbacks' => [
    'sync_now' => function( array $args ): array {
        // ... синхронизация ...
        return [ 'message' => 'Запущено' ];
    },
],
```

---

## Создание кастомного поля

Чтобы добавить новый тип поля (например, `Toggle Switch` или `ColorPicker`), создайте класс, наследующий
`Art\Settings\Fields\Field`, и укажите имя его шаблона.

### Класс поля (`src/Fields/ColorPicker.php`)

```php
namespace MyPlugin\Fields;

use Art\Settings\Fields\Field;

class ColorPicker extends Field {

    /**
     * Возвращает имя файла шаблона без расширения
     * Файл должен лежать в templates/fields/color-picker.php
     */
    public function get_template_name(): string {
        return 'color-picker';
    }

    /**
     * Кастомная санитаризация значения поля при сохранении
     */
    public function sanitize( mixed $value ): string {
        $value = sanitize_hex_color( (string) $value );
        return $value ?: $this->get_default();
    }
}

```

### Шаблон поля (`templates/fields/color-picker.php`)

```php
<?php
/**
 * @var \MyPlugin\Fields\ColorPicker $field
 * @var mixed                        $value
 */
?>
<div class="art-field-color-picker">
    <label for="<?php echo esc_attr( $field->get_id() ); ?>">
        <?php echo esc_html( $field->get_label() ); ?>
    </label>
    <input 
        type="color" 
        id="<?php echo esc_attr( $field->get_id() ); ?>" 
        name="<?php echo esc_attr( $field->get_name() ); ?>" 
        value="<?php echo esc_attr( $value ); ?>"
    />
    <?php if ( $field->get_description() ) : ?>
        <p class="description"><?php echo esc_html( $field->get_description() ); ?></p>
    <?php endif; ?>
</div>

```

---

## Кастомная секция (Custom Section Render)

Если вам нужно вывести секцию со сложной разметкой, интерактивными элементами или графиками, задайте параметр `callback`
в конфигурации секции.

```php
$config = [
    // ...
    'tabs' => [
        'dashboard' => [
            'title'    => 'Дашборд',
            'sections' => [
                'analytics' => [
                    'title'    => 'Статистика системы',
                    'callback' => function( array $section, array $saved_data, $renderer ) {
                        ?>
                        <div class="my-custom-analytics-section">
                            <h3><?php echo esc_html( $section['title'] ); ?></h3>
                            <p>Здесь выводится произвольная информация, не связанная со стандартными полями.</p>
                            <div class="stat-card">
                                <span>Всего записей:</span>
                                <strong><?php echo esc_html( $saved_data['total_count'] ?? 0 ); ?></strong>
                            </div>
                        </div>
                        <?php
                    },
                ],
            ],
        ],
    ],
];

```

---

### Кастомная секция с отдельным файлом шаблона

Если кастомная секция содержит сложный HTML и его нужно вынести из конфигурационного файла в отдельный шаблон, укажите в
`callback` подключение этого файла через `include`:

```php
$config = [
    'option_key' => 'my_options',
    'menu'       => [ 
        'page_title' => 'Настройки',
        'menu_slug'  => 'my-settings',
    ],
    'tabs'       => [
        'dashboard' => [
            'label'    => 'Дашборд',
            'sections' => [
                'analytics' => [
                    'title'         => 'Статистика системы',
                    'template_path' => MY_PLUGIN_DIR . 'templates/admin/sections/analytics.php',
                    'callback'      => function( array $section, array $saved_data ) {
                        $template = $section['template_path'] ?? '';
                        
                        if ( file_exists( $template ) ) {
                            include $template;
                        }
                    },
                ],
            ],
        ],
    ],
];

```

#### Файл шаблона секции (`templates/admin/sections/analytics.php`)

Внутри подключенного файла доступны переменные `$section` и `$saved_data`:

```php
<?php
/**
 * @var array $section    Массив конфигурации текущей секции
 * @var array $saved_data Все сохраненные опции текущего option_key
 */
?>
<div class="ast-custom-section-analytics">
    <h3><?php echo esc_html( $section['title'] ); ?></h3>
    
    <div class="ast-analytics-grid">
        <div class="ast-card">
            <h4>Текущий статус</h4>
            <p><?php echo esc_html( $saved_data['api_status'] ?? 'Неактивен' ); ?></p>
        </div>
    </div>
</div>

```

---

Логика изоляции вынесена в файл шаблона без засорения основного `$config`.

---

### Получение сохраненных значений в коде плагина

Пример того, как безопасно читать сохраненные данные в любом месте приложения через `SettingsRepository`.

```php
use Art\Settings\Repositories\SettingsRepository;

$repository = new SettingsRepository( 'my_plugin_options' );

// Получить все настройки массивом
$all_settings = $repository->get();

// Получить конкретное поле с фолбэком
$api_key = $all_settings['api_key'] ?? 'default_key';

```

### Переопределение шаблонов библиотеки из плагина

Объяснение фолбэк-механизма: как подменить дефолтный шаблон библиотеки (например, `layout.php` или `notice.php`) на
свой.

1. Укажите путь к вашим шаблонам в конфиге:

```php
'template_path' => plugin_dir_path( __FILE__ ) . 'templates/admin/settings',

```

2. Положите нужный файл в папку плагина:

```text
my-plugin/
└── templates/
    └── admin/
        └── settings/
            ├── layout.php          <-- Заменит стандартный layout библиотеки
            └── fields/
                └── text.php        <-- Заменит только шаблон текстового поля

```

Все отсутствующие шаблоны автоматически подгрузятся из каталога `vendor/art/settings/templates`.

---
## SCSS-кит дашборда (dashboard kit)

Общие элементы интерфейса дашборда, которые раньше копировались в каждый плагин
(`skl-dedup-scan`, `skl-title-uniq`, `skl-product-feed`): палитра, HTMX-база, тулбар
со статусом, карточки, метрики, стадии пайплайна, бейджи, пагинация, debug-панель,
info-карточки.

> Полный справочник классов и правила применения — в
> [docs/ui-kit.md](docs/ui-kit.md).

### Исходники

Модули лежат в `src/scss/dashboard/`:

| Модуль              | Что содержит                                                                                                            |
|---------------------|-------------------------------------------------------------------------------------------------------------------------|
| `variables` | Палитра `$color-*`, `$status-*`, `$breakpoint-*`, WP-палитра `$wp-*` |
| `base` | `@keyframes` (`htmx-btn-spin`, `loading-pulse`, `shake`), `.htmx-indicator`, `.ast__loading`, `.ast__is-hidden` |
| `blocks/controls` | `.ast__controls` (тулбар + статус-точка + пульс), `.ast__btn-start/stop` |
| `blocks/card` | `.ast__card`, `.ast__empty`, `.ast__legend` |
| `blocks/stats` | `.ast__stat-grid`, `.ast__stat-card` (variants `--success/--skip/--total/--link/--cta`) |
| `blocks/pipeline` | `.ast__pipeline`, `.ast__stage` |
| `blocks/badge` | `.ast__badge` |
| `blocks/pagination` | `.ast__pagination` |
| `blocks/debug` | `.ast__debug`, `.ast__debug-card`, debug-кнопки |
| `blocks/info` | `.ast__info` |
| `blocks/table` | `.ast__table-bar` (тулбар), `.ast__table-wrap` (скролл + отступ), `.ast__table-data[--fixed]`, `.ast__journal` |
| `blocks/filters` | `.ast__filter-panel`, `.ast__filter-grid`, `.ast__filter-field`, `.ast__range` (двойной слайдер min/max) |
| `blocks/alert` | `.ast__alert--info/--warning/--error` (цветные инфо-блоки) |
| `blocks/progress` | `.ast__progress`, `.ast__progress-bar` (прогресс-бар) |

### Подключение через SCSS-исходники

Плагин подключает кит через `@use`, для этого в sass-loader добавляется
`includePaths` на `vendor/art/settings/src/scss`:

```js
// webpack.config.js
{
	loader: 'sass-loader', options
:
	{
		implementation: require( 'sass' ),
			sassOptions
	:
		{
			includePaths: [ path.resolve( __dirname, 'vendor/art/settings/src/scss' ) ]
		}
	}
}
```

```scss
// src/scss/admin-style.scss
@use "dashboard/variables" as *;
@use "dashboard/base";
@use "dashboard/blocks/controls";
@use "dashboard/blocks/card";
@use "dashboard/blocks/stats";
@use "dashboard/blocks/badge";
@use "dashboard/blocks/pagination";

// Дальше плагин-специфичные блоки.
@use "blocks/plugin-specific";
```

### Стандарт классов

Все классы либы имеют префикс `ast` и строятся по BEM: блок `ast__<block>`,
элемент `ast__<block>-<element>`, модификатор `--<modifier>`
(например `.ast__controls`, `.ast__stat-card-label`, `.ast__alert--warning`).
Исключение — системные классы HTMX (`.htmx-indicator`, `.htmx-request`), их имя
задаёт сам htmx. Общие keyframes (`htmx-btn-spin`, `loading-pulse`, `shake`)
лежат в `src/scss/keyframes.scss` и подключаются и в `ast-admin-style`, и в кит:
дополнительно их определять в плагинах не нужно.

Если нужно переопределить переменные — используйте `@use "dashboard/variables" with (...)`.

### Готовый CSS

Для плагинов, которые не собирают свои стили, собирается пребилт
`assets/css/ast-dashboard-style.min.css` (webpack entry `ast-dashboard-style`).

С версии 2.4.0 либа сама регистрирует готовые ассеты на всех админ-страницах
(`admin_enqueue_scripts`, приоритет 0): хендлы `ast-admin-style`, `ast-dashboard-style`,
`ast-admin-script`, `ast-admin-htmx`. Подключение — одним вызовом, без ручных URL до
vendor-копий:

```php
wp_enqueue_style( 'ast-dashboard-style' );
```

На страницах настроек, рендерящихся через `SettingsManager`, dashboard-стиль подключается
автоматически; потребители со собственной dashboard-сборкой отключают дубль через
`'dashboard_style' => false` в конфиге.

---

## Импорт/экспорт настроек (Transfer)

Механизм переноса настроек между сайтами: экспорт переносимых полей опции в JSON-конверт, обязательный
предпросмотр с diff, применение (merge/replace), резервная копия перед `replace` и откат. Подключается
опционально, только opt-in флагом в конфиге настроек.

### Включение

```php
$config = [
    'option_key'       => 'my_plugin_options',
    'plugin'           => 'my-plugin', // слаг плагина для конверта; фолбэк — каталог plugin_file/plugin_dir
    'transfer'         => true,        // включает вкладку «Экспорт/Импорт» и admin-post-обработчики
    'transfer_exclude' => [ 'legacy_field' ], // дополнительные id полей, исключаемых из переноса
    // ...
];

$manager = new SettingsManager( $config );
$manager->init();
```

- Без `'transfer' => true` вкладка «Экспорт/Импорт» не создаётся, admin-post-обработчики не регистрируются.
- Вкладка рендерится шаблоном `templates/transfer.php` (переопределяемым через `'template_path'` плагина).
- Транспорт (кнопки, nonce, загрузка файла, capability `manage_options`) реализован в `Art\Settings\Transfer\TransferAdmin`.
- Headless-фасад для CLI/другого кода — `Art\Settings\Transfer\TransferService`
  (`export_json()`, `preview_from_json()`, `apply()`, `discard_preview()`, `rollback()`, `backup_info()`).

### Формат файла

```json
{
  "schema": "art-settings-transfer",
  "version": 1,
  "option_key": "my_plugin_options",
  "plugin": "my-plugin",
  "plugin_version": "1.0.0",
  "exported_at": "2026-12-18T10:00:00+00:00",
  "fields": {
    "enabled": true,
    "percent": 15
  }
}
```

- `schema` — константа `art-settings-transfer`, `version` — `1`; несовпадение — отказ импорта.
- `option_key` и `plugin` проверяются при импорте: файл чужого плагина/опции отклоняется.
- `fields` — только зарегистрированные поля из белого списка `TransferFieldCatalog`: не `Button`, не sensitive,
  не из `transfer_exclude`. Ключи опции, не входящие в зарегистрированные поля (в т.ч. секреты из БД), в экспорт
  не попадают даже при наличии в опции и при импорте не затрагиваются.

### `sensitive` и исключения

- Признак `Field::sensitive => true` (в массиве аргументов любого поля) исключает поле из экспорта, импорта,
  diff и предпросмотра. В HTML-атрибуты признак не выводится.
- `Repeater` с любым sensitive-подполем (рекурсивно) исключается из переноса **целиком** — частичной фильтрации
  строк/подполей нет (`Field::is_sensitive_tree()`).
- Дополнительные исключения — `'transfer_exclude' => [ 'id', ... ]` в конфиге настроек.
- Для секретов (ключи API, пароли, токены) обязательно ставьте `'sensitive' => true`.

### Режимы импорта

- `merge` (по умолчанию) — меняются только поля, присутствующие в `fields` файла.
- `replace` — перезаписываются все переносимые поля: отсутствующие в файле получают sanitized default
  (`sanitize( default )`). Непереносимые/sensitive/excluded/чужие ключи опции сохраняются; `reset()`/`delete()`
  опции не вызываются.
- Запись выполняется одним `repository->update()` с последующим `clear_cache()`.

### Строгость и предпросмотр

- Неизвестный, sensitive или excluded ключ в `fields` файла → предупреждение (warning), ключ игнорируется;
  его значение не читается и не санитайзится.
- Невалидное значение зарегистрированного переносимого поля (тип, опции select/radio, формат, лимиты Repeater) →
  ошибка в списке и **блокировка всего импорта**: ничего не записывается (`ok = false`, `fields = []`).
- Предпросмотр обязателен: перед применением показывается diff «поле: было → станет» (`changed`), предупреждения и
  список игнорируемых полей. Кандидат сохраняется в transient `ast_transfer_preview_<32 hex>` на 30 минут и привязан
  к пользователю, `option_key` и режиму; применение повторно проверяет привязку и удаляет transient.
- Загружаемый файл — не более 1 МБ; читается в память, в `uploads` не сохраняется.

### Резервная копия и откат

- Перед применением `replace` снимок всей опции сохраняется в отдельный слот (`autoload = false`)
  `{option_key}_ast_transfer_backup` (метаданные: время, пользователь, режим, версия плагина).
- Вкладка показывает доступность снимка и кнопку отката (с подтверждением). Откат восстанавливает опцию из слота
  через `update()` + `clear_cache()` и удаляет слот. Слот один — повторный `replace` перезаписывает предыдущий.
- `merge` резервную копию не создаёт.

### Безопасность

- Capability из `menu.capability` (default `manage_options`), nonce с `option_key` в action для каждого действия
  (`export`/`preview`/`apply`/`rollback`), сверка `option_key` POST со своим — чужой обработчик молча игнорирует запрос.
- Загрузка только через `$_FILES` с `UPLOAD_ERR_OK`/`is_uploaded_file` и лимитом размера.

### CLI

Если у плагина есть WP-CLI-обёртка над `TransferService`, она использует тот же движок (пример — `skl-wallet`:
`wp sklw settings export [--output=<file>]`, `wp sklw settings import <file> [--replace] [--dry-run] [--yes]`).
Без `--yes` и при `--dry-run` настройки не изменяются, предпросмотр отбрасывается через `discard_preview()`.

### Логирование

- Логгер — `Art\Settings\Transfer\TransferLogger`, префикс `[art-settings][transfer]`.
- `debug`/`info`/`warning` пишутся только при `WP_DEBUG`; `error` — всегда. Оба режима управляются фильтром
  `art_settings_transfer_log_enabled` (`(bool) $enabled, string $level, string $message`).
- Значения полей, секреты и сырой JSON в лог не передаются: только имена полей, счётчики, коды ошибок.
- Для тестов writer/filter-замыкания инъекцируются в конструктор `TransferLogger`.

### Известные ограничения

- Импорт принимает только зарегистрированные переносимые поля конфига сайта: поля, которых нет в конфиге
  (например, от другой версии плагина), игнорируются с предупреждением.
- Кастомный `Field::sanitize()` может иметь побочные эффекты помимо нормализации значения — валидатор Transfer
  проверяет тип/опции до `sanitize()`, но не отменяет побочные эффекты реализации поля.
- `Repeater` с sensitive-подполем не переносится целиком (потенциально можно потерять и несекретные подполя).
- `replace` сбрасывает все переносимые поля, отсутствующие в файле, к умолчаниям — используйте `merge`, если
  файл содержит только часть настроек.
- Снимок отката хранится в одном слоте и не версионируется; `merge`-импорт откатить нельзя.

---

## Changelog

### 2.10.0

* **HTMX — capability на колбек:** записи карты `htmx_callbacks` / фильтра `art_settings_htmx_callbacks` могут быть
  либо plain `callable` (capability из `menu.capability`, как раньше), либо дескриптором
  `['callback' => callable, 'capability' => string]` с собственной capability колбека (`capability` опциональна,
  по умолчанию — базовая). Поток `HtmxHandler::handle()`: nonce → resolve колбека → capability колбека → вызов;
  неизвестный action у пользователя без базовой capability — 403 (не раскрываем существование actions), у админа —
  400. Обратная совместимость: все существующие подписчики с plain callable работают без изменений.
* **Тесты:** 7 новых кейсов `HtmxHandlerTest` (дескриптор с собственной capability при denied menu.cap, отказ
  дескриптора 403, наследование базовой capability, plain callable не-админу 403, unknown action не-админу 403,
  дескриптор из фильтра, merge дескриптор+plain) — 232 теста / 988 ассертов.

### 2.9.1

* **Fix:** `formnovalidate` на кнопках «Экспорт настроек (JSON)», «Применить импорт» и «Откатить последний
  replace» — поле файла с `required` в общей форме больше не блокирует их сабмит; кнопка «Предпросмотр импорта»
  по-прежнему требует выбранный файл.

### 2.9.0

* **Transfer — импорт/экспорт настроек:** opt-in `'transfer' => true` в конфиге, вкладка «Экспорт/Импорт»
  (`TransferAdmin`, `TransferTab`, `templates/transfer.php`), JSON-конверт `art-settings-transfer` v1, белый список
  полей (`TransferFieldCatalog`), признак `Field::sensitive` (включая исключение Repeater с sensitive-подполем
  целиком) и `transfer_exclude`, строгая валидация (`TransferValidator`), обязательный предпросмотр с diff
  (`TransferPreviewStore`), применение merge/replace одним `update()`, бэкап `{option_key}_ast_transfer_backup`
  и откат, лимит файла 1 МБ, headless-фасад `TransferService`, логгер `TransferLogger` с префиксом
  `[art-settings][transfer]` и фильтром `art_settings_transfer_log_enabled`.
* **Docs:** исправлена кодировка README (восстановлен UTF-8 из истории), добавлен раздел «Импорт/экспорт настроек
  (Transfer)».

### 2.8.0

* Логи: в журнал только `error` — удалены все info/debug/warn вызовы и `MenuGroup::log()`/`debug_enabled()`
  (вместо них защищённый `error_log()` только для `create()` с пустым `menu_slug`); `HtmxHandler::error_log()`
  (nonce/capability/unknown action) сохранён;
* JS: удалён отладочный `logFix`/`window.astSettingsDebug` (`[FIX]` в консоли) из `src/js/admin-script.js`,
  `assets/js/ast-admin-script*.js` пересобраны.

### 2.7.0

* Repeater::sanitize(): rows where every field equals its sub-field default are now dropped 
  (template DOM row + added-but-empty row) - empty rows no longer accumulate in the option on every save;
* Repeater::sanitize(): no more min_rows padding - display padding stays render-only;
* Template repeater row renders its fields with disabled (hidden template div is submitted with the form);
* Field::set_attribute() - set/unset single HTML attribute (used by disabled template fields);
* JS: repeater row clone removes disabled from cloned fields;
* Tested: phpunit 76/180 (4 new sanitize tests).

### 2.6.0

* `MenuGroup` — абстракция «группа top-level меню» (`Art\Settings\MenuGroup`). Любой плагин-член вызывает
  `MenuGroup::create( $config )` (menu_title/menu_slug/capability/icon/position/anchor/description) и
  `add_member( $item )` (menu_title/menu_slug/description). Первый `create()` регистрирует `admin_menu` (priority 5 —
  до подменю членов на приоритетах 10+) и `admin_enqueue_scripts`; повторные `create()` с тем же slug — singleton
  (хуки строго один раз). `add_section_menu()` — fail-open: нет членов — раздел не создаётся. Лендинг «Обзор» строит
  карточки из фактических `$submenu` группы + метаданных членов; селекторы нейтральные (`menu-group-*`), стили карточек
  — `src/scss/menu-group/_cards.scss` → пребилт `ast-dashboard-style` (либа сама подключает стиль на странице лендинга:
  хендл из `SettingsManager::register_assets()` либо fallback-регистрация по копии либы). Реордер позиции относительно
  якоря — `custom_menu_order`/`menu_order` (фильтры вешаются только при непустом `anchor`). Логирование нейтральное
  `error_log` (либа не зависит от art/lib-tools): WARN/ERROR всегда, INFO/DEBUG за гейтом WP_DEBUG/фильтра
  `art_settings_menu_group_debug`.
* Тесты: `tests/Unit/MenuGroupTest.php` (15 тестов: singleton create(), priority-5 регистрация, fail-open, меню+«Обзор»,
  реордер 4 кейса, карточки+метаданные, guard enqueue).

### 2.4.0

* `Helpers\NoticeException` — исключение-носитель готового HTML-ответа для HTMX-колбеков
  (message = готовый `Notice::html()`). Ошибка валидации на любом уровне вложенности колбека
  идёт через `throw new NoticeException( Notice::html(...) )`; catch на верхнем уровне
  возвращает HTML в JSON `{ result }` без обрыва ob-буфера `wp_die()`. Паттерн перенесён
  из skl-product-feed — не копируйте локальные RenderException-классы в плагинах.
* Регистрация общих ассетов: `SettingsManager::register_assets()` на `admin_enqueue_scripts`
  (приоритет 0) регистрирует стабильные хендлы `ast-admin-style`, `ast-dashboard-style`,
  `ast-admin-script`, `ast-admin-htmx` — плагины подключают их по необходимости
  (`wp_enqueue_style( 'ast-dashboard-style' )`), в том числе на собственных админ-страницах
  вне art/settings. Источник — копия либы, из которой загружен класс (`get_self_root()`:
  строковый путь кандидата с тем же `realpath`, т.к. `__DIR__` сквозь junction в dev уходит
  вне wp-content). Идемпотентно, min-версия предпочтительнее, fail-open при неадресуемом корне.
* Автоподключение dashboard-стиля: `enqueue_assets()` на страницах настроек либы дополнительно
  подключает `ast-dashboard-style` (классы `ast__*` нужны хрому либы — skeleton/notice — и
  шаблонам потребителя). Потребители со собственной сборкой dashboard-SCSS отключают через
  `'dashboard_style' => false`. Ручное подключение vendor-копий CSS в плагинах — не использовать.

### 2.3.0

* Цветные кнопки: модификаторы `.ast__btn--danger/--success/--warning/--info` для штатных кнопок WP. С
  `.button-primary` — заливка цветом и белый текст, с `.button` / `.button-secondary` — цветная обводка и текст.
  Блок `src/scss/dashboard/blocks/_buttons.scss`, палитра `$button-colors` в `_variables.scss`.

### 2.2.0

* Универсальный скелетон: партиал `templates/parts/skeleton.php` рендерит внешнюю обёртку (root — зона оверлея
  плагина) и внутреннюю «карточку» `.ast__skeleton-card`; классы модалки плагина больше не накладываются на элементы
  тела. Новые параметры `variant` (default `modal-rows`), `card` (default true), `class_card`; варианты регистрируются
  фильтром `art_settings_skeleton_variants` (slug => путь к шаблону). Встроены варианты `modal-rows` и `rows`
  (`templates/parts/skeleton/`).

### 2.1.0

* Скелетон загрузки: блок `src/scss/dashboard/blocks/_skeleton.scss` (`.ast__skeleton*`, keyframe
  `shimmer-animation` в `src/scss/keyframes.scss`) и параметризованный партиал
  `templates/parts/skeleton.php` (`rows`, `with_number`, `id`, `class`).
* Модификатор `.ast__badge--bootstrap` (WP-палитра orange, импорт товара).
* Модификатор `.ast__stage-metric--bold` — выделение всей строки метрики без фона (label/value — голые span'ы).
* Хелпер `Art\Settings\Helpers\Notice::html()` — единый рендер нотисов поверх `templates/notice.php`
  (аргументы `strong`, `dismissible`, `oob_target`, `allow_html`); в `notice.php` добавлена кнопка закрытия
  `.notice-dismiss`.

### 2.0.0

* Единый стандарт классов: всё в `ast__<block>[-<element>][--<modifier>]`.
  Dashboard-кит переименован (`scan-*`/`stat-*`/`pagination`/`table-*`/`filter-*`/`range`/
  `alert`/`progress`/`journal` → `ast__*`); `skl-title-uniq` переведён на новые имена.
* Убраны осиротевшие классы-копии из product-feed (`.section-settings`, `.mapping-*`,
  `.status-indicator`, `.settings-wrapper`, `.accordion-item`, `.js-spoiler-*` и т.п.);
  удалён `blocks/_status.scss`. Свитч переведён на `.ast__switch`/`.ast__slider`
  (`templates/fields/toggle.php` — ломающее изменение разметки).
* Новый модуль `src/scss/keyframes.scss` (`htmx-btn-spin`, `loading-pulse`, `shake`) —
  keyframes подключены и в `ast-admin-style`, и в кит; в плагинах больше не нужны.
* Добавлены `blocks/_filters.scss`, `blocks/_alert.scss`, `blocks/_progress.scss`.
* Справочник классов и правил — `docs/ui-kit.md`.

### 1.7.0

* Табличный блок дашборда `blocks/table`: `.table-bar` (тулбар над таблицей),
  `.table-wrap` (скролл-обёртка + отступ после таблицы), `.table-data` / `.table-data--fixed`
  (широкая таблица с `vertical-align: top`), `.journal` / `.journal__title` (заголовок + таблица). Устраняет дубли из
  `skl-dedup-scan`, `skl-title-uniq`, `skl-core` (`.journal-bar`, `.purge-actions`,
  `.bulk-bar`, `.group-table-wrap`, `.sklc-hygiene__scroll`, `.group-table`, `.skltu-journal` и т.д.).

### 1.6.0

* Новый SCSS-кит дашборда `src/scss/dashboard/`: палитра (`variables`), HTMX-база (`base`) и блоки
  `controls/card/stats/pipeline/badge/pagination/debug/info` — общие элементы, которые раньше копировались в каждый
  плагин (`skl-dedup-scan`, `skl-title-uniq`, `skl-product-feed`).
* Подключение через `@use "dashboard/..."` (в sass-loader добавить `includePaths` на
  `vendor/art/settings/src/scss`); пребилт — новый webpack entry `ast-dashboard-style`
  (`assets/css/ast-dashboard-style.min.css`).

### 1.5.3

* Репитер: под-поля обёрнуты в `.ast__repeater-fields` (CSS Grid `auto-fill minmax(180px, 1fr)`) — поля не сжимаются
  ниже 180px и переносятся на новые линии при нехватке ширины (корректно в узкой ячейке `form-table`, 2/3/5 полей в
  строке).
* Контролам в строке репитера задан `max-width: 100%`; кнопка удаления прижата вправо.

### 1.5.2

* Фикс: `box-sizing: border-box` на поддереве `.ast__repeater` — строка `width: 100%` + `padding`/рамка больше не
  вылезают за контейнер.
* Рефакторинг SCSS: `admin-style.scss` разбит на блоки `src/scss/blocks/` (`_header`, `_tabs`, `_body`, `_section`,
  `_status`, `_accordion`, `_actions`, `fields/_toggle`, `fields/_repeater`); входной файл — только `@use`-импорты.
  Скомпилированный CSS не изменился.

### 1.5.1

* Репитер: кнопка «Добавить» продублирована сверху и снизу строк.
* Лейбл строки (`row_label`) копируется при добавлении: в шаблонной строке рендерится `#__INDEX__`, JS перенумеровывает
  его в `#N`.
* Стили строк: поля растягиваются на всю ширину, лейбл над инпутом (меньший размер шрифта).
* `RepeaterRenderTest` — юнит-покрытие рендера (кнопки, лейбл, обёртки).

### 1.5.0

* Поле `Toggle` — переключатель-слайдер (`.switch`).
* Поле `Repeater` — повторяющиеся строки вложенных полей с JS-добавлением/удалением и реиндексацией
  `name`/`id`/`for`.
* Поле `Button` с HTMX: колбеки через `htmx_callbacks` в конфиге, ответ `{ result: <mixed> }`.
* Интеграция HTMX: webpack-бандл `ast-admin-htmx`, общий диспетчер HTMX-колбеков.

### 1.4.1

* дополнительные колнки для вкладок

### 1.4.0

* Перемещение подменю после регистрации: `menu.position` в конфиге теперь (кроме передачи в
  `add_submenu_page`/`add_menu_page`) сортирует пункт в `$submenu` на хуке `admin_menu` с приоритетом `PHP_INT_MAX`:
    * `'first'` — пункт в начало списка подменю;
    * `'last'` — пункт в конец (переживает подменю, добавленные другими плагинами позже в том же хуке);
    * `int >= 0` — пункт вставляется на конкретный индекс;
    * `null`/отсутствие ключа — без изменений (обратная совместимость).
* Только числовые позиции передаются в `add_submenu_page`/`add_menu_page`; строки (`'first'`/`'last'`) передаются как
  `null`, чтобы не провоцировать `_doing_it_wrong` — реордер выполняется на `admin_menu` `PHP_INT_MAX`.
* `SettingsManager` работает с `global $submenu` напрямую; отдельный `admin_menu` хук с
  `PHP_INT_MAX` и ручная перекладка `move_submenu_last` в плагине больше не нужны.
* PHPUnit-тесты перекладки: конец/начало/индекс, отсутствующий пункт, `last`/`first`/`int`, нормализация числа.
* `phpcs.xml`: отключен `WordPress.WP.GlobalVariablesOverride` — легитимная работа с `$submenu`.

### 1.3.2

* Хук шапки обертки: класс на основе `menu_slug` (`d0409ad`).

### 1.3.1

* Хуки шапки со скоупом `menu_slug`: свой блок info без проверки `page`.
* `<nav>` вкладок не рендерится, если вкладка одна.

**Добавлено**

| Хук                                  | Тип    | Когда                                                   |
|--------------------------------------|--------|---------------------------------------------------------|
| `ast_info_items_{$menu_slug}`        | фильтр | После глобального `ast_info_items`, только эта страница |
| `ast_before_info_items_{$menu_slug}` | экшен  | Перед списком info-пунктов, только эта страница         |
| `ast_after_info_items_{$menu_slug}`  | экшен  | После списка, только эта страница                       |

Пример: страница со slug `my-plugin-settings` — `ast_info_items_my-plugin-settings`.

**Удалено**

| Хук                     | Тип   | Почему                                                     |
|-------------------------|-------|------------------------------------------------------------|
| `ast_before_info_items` | экшен | Глобальный: любой плагин на art-settings видел чужой вывод |
| `ast_after_info_items`  | экшен | То же                                                      |

Глобальный фильтр `ast_info_items` **не** удалён: он по-прежнему применяется ко всем страницам библиотеки. Для своей
страницы используйте `ast_info_items_{$menu_slug}`.

### 1.3.0

* Сохранение мержит поля с текущей опцией: данные с неактивных вкладок не затираются. Снятый чекбокс пишется как
  `false`.
* Сброс через `SettingsRepository::reset()`, отдельный редирект `settings-reset`.
* `SanitizationService`: санитизация перед записью, декодирование при чтении, служебные ключи из опции вычищаются.
* `menu.position` передаётся и в `add_submenu_page` (WP 5.3+).
* Версия пакета больше не дублируется в `composer.json`; потребители ставят `"art/settings": "^1.0"`, цифра берётся из
  git-тега.
* PHPUnit-тесты.

### 1.2.0

* Хелперы репозитория: `get_string`, `get_int`, `get_bool` поверх `get_field_value`.

### 1.1.0

* Класс `ast` на `body` страницы настроек.
* Правки вывода полей.

### 1.0.0

* Каркас: `SettingsManager`, табы/секции, array- и object-конфиг.
* Поля: text, number, textarea, select, checkbox, radio, color picker.
* Шаблоны с фолбэком, кастомный `callback` секции, webpack-ассеты.