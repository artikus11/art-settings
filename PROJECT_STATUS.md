# PROJECT_STATUS.md

## 1. Исходные данные и контекст

* **Проект:** Модульная система настроек для WordPress-плагинов (`Art\Settings`).
* **Ключевые компоненты:**
* `SanitizationService` — рекурсивная санитизация данных перед записью в БД и декодирование спецсимволов/эмодзи при
  чтении.
* `SettingsRepository` — обёртка над `get_option` / `update_option` с кешированием в памяти и методами приведения
  типов (`get_string`, `get_int`, `get_bool`).
* `SettingsManager` — контроллер инициализации хуков WordPress, проверки прав, валидации nonce и обработки
  HTTP-запросов (сохранение/сброс).
* `PageRenderer` и шаблоны рендеринга страницы настроек, табов и секций.

---

## 2. Завершённые задачи (Текущий этап)

### 2.10.0 — HTMX: capability на колбек (2026-12-18)

* [x] **Per-callback capability:** записи карты `htmx_callbacks` / фильтра `art_settings_htmx_callbacks` —
  plain `callable` (capability из `menu.capability`) или дескриптор `['callback' => callable, 'capability' => string]`
  (`capability` опциональна, по умолчанию — базовая). `HtmxHandler::resolve_descriptor()` нормализует запись,
  невалидная запись = «колбек не найден».
* [x] **Поток `handle()`:** nonce → resolve колбека → capability колбека → вызов; неизвестный action при отсутствии
  базовой capability — 403 (не раскрываем существование actions), у админа — 400; отказ в capability колбека — 403
  с `error_log('insufficient capability')`.
* [x] **Обратная совместимость:** все существующие подписчики (`skl-product-feed`, `skl-title-uniq`,
  `skl-title-registry`, `skl-payment-*`, `skl-wallet`) с plain callable работают без изменений; merge-конвенция
  фильтра не менялась.
* [x] **Тесты:** 7 новых кейсов `HtmxHandlerTest` + helper `stub_capability_map()` — 232 теста / 988 ассертов.
* [x] **Первый потребитель:** `skl-wallet` — HTMX-таблицы «Транзакций» (`sklw_admin_tx`/`sklw_admin_legacy_tx`)
  получают capability `sklw_read_wallet` (кейс shop_manager).

### 2.9.1 — Fix: formnovalidate для кнопок без файла (2026-12-18)

* [x] **Fix:** `templates/transfer.php` — кнопки экспорта, применения импорта и отката получили `formnovalidate`;
  `required` на `transfer_file` в общей форме больше не блокирует их сабмит. Тест
  `TransferTabTest::test_export_apply_and_rollback_buttons_use_formnovalidate`.

### 2.9.0 — Transfer: импорт/экспорт настроек (2026-12-18)

* [x] **Opt-in вкладка «Экспорт/Импорт»:** `'transfer' => true` в конфиге настроек (`SettingsManager::is_transfer_enabled()`),
  слаг плагина `'plugin'` (`get_plugin_slug()`), список исключений `'transfer_exclude'`. Шаблон `templates/transfer.php`,
  рендер `Art\Settings\Transfer\TransferTab`.
* [x] **Формат и валидация:** JSON-конверт `art-settings-transfer` v1 (`TransferSchema`: `schema`/`version`/`option_key`/
  `plugin`/`plugin_version`/`exported_at`/`fields`, `decode()`, `validate_target()`, лимит файла 1 МБ,
  `BACKUP_SUFFIX = '_ast_transfer_backup'`, `PREVIEW_TTL = 1800`); белый список переносимых полей
  `TransferFieldCatalog` (без `Button`, sensitive и excluded); строгая проверка `TransferValidator` (неизвестные/
  sensitive/excluded ключи — warning + игнор, невалидное значение переносимого поля — блокировка всего импорта).
* [x] **Признак секретности:** `Field::$sensitive` (`'sensitive' => true` в аргументах, `is_sensitive()`);
  `Repeater::has_sensitive_subfield()`/`is_sensitive_tree()` — Repeater с любым sensitive-подполем исключается
  из Transfer целиком.
* [x] **Экспорт/применение/откат:** `TransferExporter` (`export_array()`/`export_json()`); `TransferApplier`
  (кандидат merge/replace, diff, transient-предпросмотр, один `repository->update()` + `clear_cache()`, бэкап опции
  в `{option_key}_ast_transfer_backup` перед `replace`, `rollback()`, `backup_info()`); `TransferPreviewStore`
  (`ast_transfer_preview_<32hex>`, привязка к `user_id`/`option_key`/режиму, TTL 30 мин); headless-фасад
  `TransferService` (`export_json()`, `preview_from_json()`, `apply()`, `discard_preview()`, `rollback()`,
  `backup_info()`).
* [x] **Админка:** `TransferAdmin` — admin-post-обработчики `art_settings_transfer_{export,preview,apply,rollback}`
  с capability из `menu.capability`, nonce с `option_key` в action, проверкой `option_key` POST и загрузкой через
  `$_FILES` (1 МБ, в `uploads` не сохраняется).
* [x] **Логирование:** `TransferLogger` — префикс `[art-settings][transfer]`, `debug/info/warning` только при
  `WP_DEBUG`, `error` — всегда, фильтр `art_settings_transfer_log_enabled`, контекст без значений полей/секретов;
  writer/filter инъекцируются в тестах.
* [x] **Стили:** блок `src/scss/blocks/_transfer.scss` (классы `ast__transfer*`, diff-таблица), пребилт
  `ast-dashboard-style` пересобран.
* [x] **Тесты:** `tests/Unit/Transfer/*` (Schema, FieldCatalog, Validator, Exporter, PreviewStore, Applier,
  Service, Logger, Admin, Tab) + `FieldSensitiveTest`, `SettingsManagerTransferTest` — 224 теста / 954 ассерта.
* [x] **Первый потребитель:** `skl-wallet` (`'plugin' => 'skl-wallet'`, `'transfer' => true`) + WP-CLI
  `wp sklw settings export|import [--output|--replace|--dry-run|--yes]`.
* [x] **Docs:** README — раздел «Импорт/экспорт настроек (Transfer)» + changelog `Unreleased`; README восстановлен
  в UTF-8 (кириллица была повреждена в коммите `4779afd`).
* [ ] **Открытые вопросы:**
  - разметить `'sensitive' => true` на секретных полях в плагинах сети (ключи API, токены, пароли) при подключении
    Transfer;
  - sensitive-подполя Repeater — решено исключением всего Repeater целиком (частичной фильтрации нет).

### 2.8.0 — логи только error (2026-12-16)

* [x] **PHP-логи:** в журнал остался только `error`. Из `MenuGroup` удалены все вызовы info/debug/warn
  и методы `log()`/`debug_enabled()` (фильтр `art_settings_menu_group_debug` больше не используется);
  защищённый `error_log()` оставлен только для `create()` с пустым `menu_slug`.
  `HtmxHandler::error_log()` (nonce/capability/unknown action) сохранён без изменений.
* [x] **JS-логи:** удалён отладочный `logFix()` / `window.astSettingsDebug` (`[FIX]` в консоли) из
  `src/js/admin-script.js`, пребилт `assets/js/ast-admin-script*.js` пересобран (`npm run build`).
* [x] **Тесты:** `composer test` — 76 tests, 180 assertions, зелёный.

### 2.6.0 — MenuGroup: группа top-level меню в либу (2026-12-11)

* [x] **`Art\Settings\MenuGroup`** — универсальная абстракция «группа top-level меню»: фабрика `create()` (singleton на
  menu_slug; `admin_menu` priority 5 через `has_action` guard + `admin_enqueue_scripts`), `add_member()`, fail-open
  `add_section_menu()`, лендинг «Обзор» из фактических `$submenu` + метаданных членов, реордер после якоря через
  `custom_menu_order`/`menu_order`. Перенос механики из skl-payment-paymentsgate-hub (HubsSection) в либу как общую
  точку входа для набора плагинов; хаб-специфика осталась в плагине. Классы карточек нейтральные (`menu-group-*`).
* [x] **SCSS карточек** — `src/scss/menu-group/_cards.scss` (сетка auto-fill minmax, токены dashboard-переменных),
  подключён в entry `dashboard-style.scss` → пребилт `ast-dashboard-style`. Лендинг подключает хендл
  `ast-dashboard-style` (через `SettingsManager::register_assets()` или fallback по копии либы).
* [x] **Тесты** — `tests/Unit/MenuGroupTest.php`: 15 тестов контракта (singleton, priority-5, fail-open, меню+«Обзор»,
  реордер, карточки, guard enqueue). `composer test` зелёный (72 tests).

### 2.4.0 — NoticeException: перенос паттерна HTMX-нотисов в либу (2026-10-12)

* [x] **`Helpers\NoticeException`** — исключение-носитель готового HTML-ответа для HTMX-колбеков
  (message = готовый `Notice::html()`; catch на верхнем уровне возвращает HTML в JSON `{ result }`
  без обрыва ob-буфера `wp_die()`). Паттерн мигрировал из skl-product-feed (`RenderException`) —
  до этого каждый плагин с HTMX-колбеками копировал локальный класс.
* [x] **Docblock `Notice`** — зафиксирован парный паттерн: ошибка валидации на любом уровне
  вложенности → `throw new NoticeException( Notice::html(...) )`.
* [x] **Плагин feed:** локальный `RenderException` удалён, `CategoryActionService` переведён на
  `Art\Settings\Helpers\NoticeException`.
* [x] **Регистрация ассетов либы (2026-10-14):** `SettingsManager::register_assets()` на
  `admin_enqueue_scripts` (приоритет 0) регистрирует хендлы `ast-admin-style`,
  `ast-dashboard-style`, `ast-admin-script`, `ast-admin-htmx` (идемпотентно; источник —
  копия либы из-под загруженного класса; `get_self_root()` берёт строковый путь кандидата
  с тем же `realpath`, т.к. `__DIR__` сквозь junction резолвится вне wp-content; fail-open
  при неадресуемом корне). `enqueue_assets()` автоподключает `ast-dashboard-style` на
  страницах настроек (opt-out `'dashboard_style' => false` для потребителей со собственной
  dashboard-сборкой). Повод: skl-title-registry без webpack-сборки остался без носителя
  классов `ast__*` (патч 2026-10-14-02.03), первая версия фикса — ручной enqueue vendor-копии
  в плагине — отменена как костыль.

### 2.3.0 — цветные модификаторы кнопок (2026-10-08)

* [x] **Кнопки `.ast__btn--*`:** новый блок `blocks/_buttons.scss` — модификаторы `danger/success/warning/info` для
  штатных кнопок WP. С `.button-primary` — заливка цветом и белый текст (например, красная кнопка удаления), с
  `.button` / `.button-secondary` — цветная обводка и текст; hover/focus переключают на более тёмный тон с лёгкой
  заливкой. `!important` — осознанно, чтобы перебивать стили ядра при любом порядке подключения CSS.
* [x] **Палитра:** `$button-colors` (base/hover) в `src/scss/dashboard/_variables.scss` — danger `#d63638/#b32d2e`,
  success `#46b450/#3c9342`, warning `#dba617/#b98a17`, info `$wp-accent/#135e96`.
* [x] **Prebuilt:** `assets/css/ast-dashboard-style.min.css` пересобран — содержит `.ast__btn--*` (primary и outline).
* [x] **Плагин feed:** удалён дубль `.button-remove`, в `admin-style.scss` подключен блок `dashboard/blocks/buttons`;
  кнопка «Очистить маппинг» (`donors.php`) переведена на `.ast__btn--danger`. `admin-style.min.css` пересобран.
* [x] **Docs:** `docs/ui-kit.md` — раздел «Кнопки»; README changelog 2.3.0.

### 2.2.0 — универсальный скелетон: внутренняя карточка + варианты (2026-10-08)

* [x] **Внутренняя обёртка скелетона:** партиал `templates/parts/skeleton.php` теперь рендерит внешнюю обёртку
  (`ast__skeleton-root`, на неё плагин накладывает оверлей по `id`/`class`) и внутреннюю «карточку»
  (`ast__skeleton-card`, белый фон, тень, `max-width: 900px`, `max-height: 85vh`). Классы модалки плагина больше не
  ломают верстку — они попадают на root, а не на элементы тела.
* [x] **Варианты (`variant` + фильтр):** регистрация через `art_settings_skeleton_variants` (slug => абсолютный путь
  к PHP-шаблону). Встроены `modal-rows` (default) и `rows` (только строки, для инлайн-скелетонов с `card => false`).
  Новые шаблоны: `templates/parts/skeleton/modal-rows.php`, `templates/parts/skeleton/rows.php`.
* [x] **Новые параметры:** `variant`, `card` (default true), `class_card`; старые `rows`, `with_number`, `id`, `class`
  сохранены (обратная совместимость).
* [x] **SCSS:** `blocks/_skeleton.scss` — `.ast__skeleton-card`, паддинги/бордеры/скролл тела для
  `.ast__skeleton-modal-header/-body/-footer`. `assets/css/ast-dashboard-style.min.css` пересобран.
* [x] **Тесты:** `tests/Unit/SkeletonTest.php` (root+card, варианты `modal-rows`/`rows`, `card => false`,
  `class_card`, кастомный вариант через фильтр, фолбэк) — 6 тестов / 21 ассерт, весь набор 55 тестов зелёный.
* [x] **Docs:** `docs/ui-kit.md` — структура root+card, варианты, фильтр, пример регистрации; README changelog 2.2.0.

### 2.1.0 — скелетон, модификаторы badge/stage-metric, единый рендер нотисов (2026-10-07)

* [x] **Скелетон загрузки в либе:** новый блок `blocks/_skeleton.scss` (`.ast__skeleton`, `.ast__skeleton-row`,
  `.ast__skeleton-cell--text/--input/--number`, модификаторы `--title/--icon/--button`) и keyframe
  `shimmer-animation` в `src/scss/keyframes.scss`. Параметризованный партиал `templates/parts/skeleton.php`
  (`rows` default 5, `with_number` default false, `id`, `class`) — переиспользуется между плагинами вместо
  дублей (inline-скелетон feed, осиротевший `templates/parts/skeleton.php`).
* [x] **Модификатор `.ast__badge--bootstrap`:** перенос из плагинного `sklpf-badge--bootstrap`, цвета WP-палитры
  orange, граница как в `ast__alert`.
* [x] **Модификатор `.ast__stage-metric--bold`:** `font-weight: 700` на всей строке метрики (канон dedup-scan), без
  фона; элементные классы `-label/-value` в либу не вводились.
* [x] **Единый рендер нотисов:** `Art\Settings\Helpers\Notice::html()` поверх `templates/notice.php` с аргументами
  `strong`, `dismissible` (кнопка `.notice-dismiss`, которой не хватало в шаблоне), `oob_target`
  (`hx-swap-oob="afterbegin:..."`), `allow_html` (`wp_kses_post`). Кастомный шаблон через фильтр
  `art_settings_template_path` + фолбэк на шаблон либы.
* [x] **Тесты:** `tests/Unit/NoticeTest.php` (тип→класс, dismissible, oob_target, экранирование, allow_html, strong,
  обратная совместимость с notice.php) — весь набор 48 тестов / 114 ассертов, зелёный.
* [x] **Docs:** `docs/ui-kit.md` — «Скелетоны», `--bootstrap`, `--bold` (+ примечание про голые span'ы),
  «Уведомления» (контракт `Notice::html()`); README changelog 2.1.0.
* [x] **Prebuilt:** `assets/css/ast-dashboard-style.min.css` пересобран — содержит `.ast__skeleton*`,
  `.ast__badge--bootstrap`, `.ast__stage-metric--bold`, `shimmer-animation`.

### 1.4.0 — перемещение подменю через `menu.position`

* [x] **Гарантированная позиция подменю после всех регистраций:** `SettingsManager::init()` вешает второй
  `admin_menu`-хук с приоритетом `PHP_INT_MAX`, который вызывает `apply_position( $menu )` и перекладывает пункт в
  `$submenu`. Раньше порядок фиксировался в момент регистрации (приоритет 10), и подменю, добавленные другими
  плагинами позже (например, Skl Promotion), оказывались ниже «Версий плагинов».
* [x] **Соглашение `menu.position`:** `'first'` — в начало; `'last'` — в конец; `int >= 0` — на конкретный индекс;
  `null`/без ключа — без изменений. В `add_submenu_page`/`add_menu_page` передаётся только числовое значение
  (`get_registration_position`): строки идут как `null`, чтобы не было `_doing_it_wrong`.
* [x] **Внутренние помощники:** `apply_position`, `move_submenu_last/first/at` и `extract_submenu_item` — защищённые,
  работают с `global $submenu`; отсутствующий пункт оставляет массив нетронутым.
* [x] **PHPUnit:** 9 новых тестов (перекладка, нормализация числа) — 24 теста / 50 ассертов, зелёные.
* [x] **phpcs:** отключен `WordPress.WP.GlobalVariablesOverride` (легитимная работа с `$submenu`); новых ошибок
  относительно базлайна нет.

* [x] **Изоляция сохранения данных:** Переписана логика `SettingsManager::handle_actions` с разделением на 
  `process_update`
  и `process_reset`. Сохранение теперь работает по принципу объединения (`array_merge`) текущих настроек из БД и
  пришедших из формы полей, что предотвращает сброс настроек с неактивных вкладок.
* [x] **Корректный сброс настроек:** Реализована команда сброса опций через `SettingsRepository::reset()` с отдельным
  редиректом (`settings-reset=true`) и подтверждением действия на клиенте (`confirm`).
* [x] **Системный блок информации в шапке:** Добавлен вывод системной информации (`WP-Cron` / `System Cron`, версия
  плагина) через массив `$info_items` с возможностью расширения через кастомный экшен
  `do_action('ast_title_section_info')`.
* [x] **`position` для подменю:** В `SettingsManager::register_menu()` седьмой аргумент `add_submenu_page()` берётся из
  `$menu['position']` (как у `add_menu_page`). Без ключа передаётся `null` — поведение WP по умолчанию.
* [x] **Стратегия версий `^1.0`:** Поле `"version"` убрано из `composer.json`. Версия пакета для Composer берётся из
  git-тега, потребители ставят `"art/settings": "^1.0"`.
* [x] **Скоуп хуков шапки по странице:** Рядом с глобальными `ast_info_items` / `ast_before_info_items` /
  `ast_after_info_items` вызываются `ast_info_items_{$menu_slug}` и те же суффиксы для before/after. Плагин вешается на
  свой `menu_slug` и не фильтрует чужие страницы вручную. Глобальные хуки оставлены для совместимости.
* [x] **Одна вкладка без `<nav>`:** `templates/tabs.php` не рендерит навигацию при `count( $tabs ) < 2`. CSS-скрытие
  пустого враппера больше не нужно.

---

## 3. Ключевые технические решения

### Архитектура сохранения (`SettingsManager`)

1. **Обработка булевых полей:** Поля типов `Checkbox` и `Toggle` обновляются даже при их отсутствии в `$_POST` (когда
   чекбокс снят в HTML-форме), отправляя `null` в метод `sanitize()`, что гарантирует сброс значения в `false`.
2. **Делегирование роутинга:** Входной метод `handle_save()` проверяет только права и nonce, после чего передает
   управление в `process_update()` или `process_reset()`.

```php
// Принцип обновления плоского массива настроек в process_update:
$settings = $this->repository->get();

foreach ( $this->get_registered_fields() as $field_id => $field_object ) {
    $is_in_post = array_key_exists( $field_id, $_POST );
    $is_boolean = $field_object instanceof \Art\Settings\Fields\Checkbox
               || $field_object instanceof \Art\Settings\Fields\Toggle;

    if ( $is_in_post || $is_boolean ) {
        $raw_value            = $_POST[ $field_id ] ?? null;
        $settings[ $field_id ] = $field_object->sanitize( $raw_value );
    }
}

$this->repository->update( $settings );

```

### Меню (`register_menu`)

При непустом `parent_slug` вызывается `add_submenu_page()`. С WP 5.3 у неё есть `$position`; раньше конфиг `menu.position`
работал только у верхней страницы. Приоритет хука `admin_menu` по-прежнему 10, отдельного ключа в конфиге нет.

С 1.4.0 `menu.position` также сортирует пункт в `$submenu` в конце `register_menu()`: `'first'` / `'last'` / `int`.
Это делает позицию устойчивой к подменю, добавленным другими плагинами позже в тот же хук. Внутренние
`move_submenu_*` менять не нужно — они перекладывают пункт по слагу внутри $submenu родителя.

### Версии

Захардкоженная `"version": "1.3.0"` в `composer.json` ломает SemVer для VCS-установки: Composer игнорирует теги и отдаёт
одну цифру. Источник правды — git-тег. Constraint `^1.0` пускает патчи и миноры 1.x, мажор режет.

### Хуки шапки (`layout.php`)

Порядок: сначала общий фильтр/экшен, затем вариант с `menu_slug`. Потребитель без проверки `page` подписывается на
`ast_info_items_{$menu_slug}` (и `ast_before_info_items_{$menu_slug}` / `ast_after_info_items_{$menu_slug}`).

### Табы (`tabs.php`)

`<nav class="ast__tabs-wrapper">` выводится только если вкладок две и больше. Класс `ast__tabs-wrapper--empty` и правило
в SCSS не добавлялись: пустой nav в DOM не нужен.

---

## 4. Изменённые файлы

* `src/php/SettingsManager.php` — седьмой аргумент `add_submenu_page()`: `$menu['position'] ?? null`; новый
  `reorder_submenu()` и помощники `move_submenu_*`/`extract_submenu_item`.
* `tests/Unit/SettingsManagerTest.php` — 7 тестов перекладки подменю.
* `tests/Support/TestableSettingsManager.php` — раннеры `run_move_submenu_*` и `run_reorder_submenu`.
* `phpcs.xml` — отключен `WordPress.WP.GlobalVariablesOverride`.
* `composer.json` — удалено поле `"version"`.
* `composer.lock` — пересчитан `content-hash`, подтянулись dev-зависимости после `composer update`.
* `templates/layout.php` — второй `apply_filters( "ast_info_items_{$menu_slug}" )`; `do_action` before/after с тем же
  суффиксом.
* `templates/tabs.php` — early return, если вкладок меньше двух.

---

## 5. Результаты проверки

* **Переключение вкладок:** При сохранении формы на Табе А данные с Таба Б не стираются из базы данных.
* **Снятие чекбоксов:** Отключение чекбокса корректно записывает `false` в соответствующий ключ массива настроек.
* **Сброс:** Кнопка «Сбросить настройки» очищает опцию в БД до пустого массива `[]`.
* **Подменю:** `position` из конфига `menu` доходит до `add_submenu_page()` и (с 1.4.0) сортирует пункт в `$submenu`
  — пункт стабильно последний/первый/на заданном индексе после всех регистраций.
* **Composer:** в `composer.json` нет `"version"`; установка по `^1.0` заработает только после появления git-тега `1.x`.
* **Хуки шапки:** фильтр `ast_info_items_{menu_slug}` меняет блок только на своей странице; глобальный `ast_info_items`
  по-прежнему виден всем потребителям библиотеки.
* **Одна вкладка:** `<nav>` в разметке нет, отдельный CSS не требуется.

---

## 6. Отклоненные / Несработавшие подходы

* **Фильтрация полей строго по текущему табу при сохранении (`get_fields_by_tab`):** Избыточная логика для системы с
  единым плоским массивом настроек. Отклонено в пользу проверки наличия ключей в `$_POST` в сочетании с явной проверкой
  типов булевых полей (`instanceof Checkbox`).

---

## 7. Следующие шаги разработки (Backlog)

1. **Тег релиза 1.x:** без git-тега constraint `^1.0` из VCS-репозитория не резолвится, остаётся только `dev-master`.

2. **Унификация HTML-атрибутов в рендере полей:**

* Заложить в базовый класс поля / рендерер поддержку всех стандартных HTML-атрибутов (`placeholder`, `disabled`,
  `readonly`, `required`, `min`, `max`, `step`, `pattern`, `autocomplete`, `data-*` атрибуты) для всех базовых типов (
  `text`, `number`, `textarea`, `select`).


3. **Добавление компонента `Toggle` (Свитч):**

* Создать класс поля `Toggle` на базе стандартного чекбокса с кастомной UI-оберткой (CSS-переключатель).
* Добавить проверку `instanceof Toggle` в `SettingsManager::process_update` для корректной обработки состояния `false`.


4. **Добавление типа поля `Multiselect`:**

* Реализовать класс поля и рендер тега `<select multiple>`.
* Обеспечить санитизацию входящего массива значений и корректное сохранение/чтение.


5. **Добавление составных полей (`MultiCheckbox` и `MultiToggle`):**

* Реализовать поля с множественным выбором (группа чекбоксов или свитчей).
* Использовать их для глобальных настроек (например, выбор списка типов записей `get_post_types()`, таксономий или ролей
  пользователей).
* Обеспечить корректную санитизацию массива выбранных ключей (сброс в пустой массив, если не выбрано ни одного
  элемента).