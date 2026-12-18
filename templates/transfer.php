<?php
/**
 * Вкладка «Экспорт/Импорт» (Transfer).
 *
 * ВАЖНО: callback-секция рендерится внутри внешней <form class="ast__form">
 * либы — вложенных <form> нет, сабмит на admin-post.php выполняется
 * атрибутами formaction/formmethod/formenctype кнопок (паттерн вкладки
 * «Операции» skl-wallet). Nonce у каждого действия свой: разные кнопки в
 * одной форме не должны перетирать поле nonce.
 *
 * @var string     $option_key
 * @var string     $plugin
 * @var string     $admin_post_url
 * @var string     $page_url
 * @var array      $actions
 * @var array      $nonce_fields
 * @var array      $nonces
 * @var int        $transferable_count
 * @var array      $excluded_ids
 * @var array      $sensitive_ids
 * @var string     $max_file_size_label
 * @var array      $notices
 * @var array|null $backup
 * @var array|null $preview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$notices = $notices ?? [];
$backup  = $backup ?? null;
$preview = $preview ?? null;
?>
<div class="ast__transfer">
	<?php foreach ( $notices as $notice ) : ?>
		<?php
		$notice_message = (string) $notice['message'];
		$notice_type    = (string) $notice['type'];
		$notice_args    = [ 'strong' => (bool) ( $notice['strong'] ?? true ) ];

		echo \Art\Settings\Helpers\Notice::html( $notice_message, $notice_type, $notice_args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::html экранирует сообщение.
		?>
	<?php endforeach; ?>

	<input type="hidden"
			name="option_key"
			value="<?php echo esc_attr( $option_key ); ?>">
	<input type="hidden"
			name="current_tab"
			value="transfer">

	<div class="ast__section ast__transfer-section ast__transfer-export">
		<h3 class="ast__section-title">Экспорт</h3>
		<input type="hidden"
				name="<?php echo esc_attr( $nonce_fields['export'] ); ?>"
				value="<?php echo esc_attr( $nonces['export'] ); ?>">
		<p class="description">
			Скачайте переносимые настройки в JSON-файл. В файл попадают только переносимые поля
			(<?php echo esc_html( (string) $transferable_count ); ?>).
		</p>
		<?php if ( ! empty( $excluded_ids ) ) : ?>
			<p class="description">
				Исключённые поля (не выгружаются и не импортируются):
				<code><?php echo esc_html( implode( ', ', $excluded_ids ) ); ?></code>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $sensitive_ids ) ) : ?>
			<p class="description">
				Секретные поля (sensitive):
				<code><?php echo esc_html( implode( ', ', $sensitive_ids ) ); ?></code>
			</p>
		<?php endif; ?>
		<p>
			<button type="submit"
					class="button"
					name="action"
					value="<?php echo esc_attr( $actions['export'] ); ?>"
					formaction="<?php echo esc_url( $admin_post_url ); ?>"
					formmethod="post"
					formnovalidate>
				Экспорт настроек (JSON)
			</button>
		</p>
	</div>

	<div class="ast__section ast__transfer-section ast__transfer-import">
		<h3 class="ast__section-title">Импорт</h3>
		<input type="hidden"
				name="<?php echo esc_attr( $nonce_fields['preview'] ); ?>"
				value="<?php echo esc_attr( $nonces['preview'] ); ?>">
		<table class="form-table ast__table"
				role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="ast_transfer_mode">Режим импорта</label></th>
					<td>
						<select id="ast_transfer_mode"
								name="transfer_mode">
							<option value="merge" selected>Дополнить (только поля из файла)</option>
							<option value="replace">Заменить (все переносимые поля)</option>
						</select>
						<p class="description">
							«Дополнить» меняет только поля из файла; «Заменить» сбрасывает отсутствующие
							переносимые поля к значениям по умолчанию (перед заменой создаётся резервная копия).
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ast_transfer_file">Файл настроек</label></th>
					<td>
						<input type="file"
								id="ast_transfer_file"
								name="transfer_file"
								accept="application/json,.json"
								required>
						<p class="description">
							JSON-файл, полученный кнопкой «Экспорт настроек». Лимит —
							<?php echo esc_html( $max_file_size_label ); ?>.
							Файл читается в память и не сохраняется на диск.
						</p>
					</td>
				</tr>
			</tbody>
		</table>
		<p>
			<button type="submit"
					class="button button-primary"
					name="action"
					value="<?php echo esc_attr( $actions['preview'] ); ?>"
					formaction="<?php echo esc_url( $admin_post_url ); ?>"
					formmethod="post"
					formenctype="multipart/form-data">
				Предпросмотр импорта
			</button>
		</p>
	</div>

	<?php if ( null !== $preview ) : ?>
		<div class="ast__section ast__transfer-section ast__transfer-preview">
			<h3 class="ast__section-title">Предпросмотр импорта</h3>
			<p class="description">
				Режим: <strong><?php echo esc_html( $preview['mode_label'] ); ?></strong>.
				Изменено полей: <?php echo esc_html( (string) $preview['changed_count'] ); ?>
				из <?php echo esc_html( (string) count( $preview['diff'] ) ); ?>.
			</p>
			<input type="hidden"
					name="<?php echo esc_attr( $nonce_fields['apply'] ); ?>"
					value="<?php echo esc_attr( $nonces['apply'] ); ?>">
			<input type="hidden"
					name="preview_id"
					value="<?php echo esc_attr( $preview['id'] ); ?>">
			<table class="widefat striped ast__transfer-diff">
				<thead>
					<tr>
						<th scope="col">Поле</th>
						<th scope="col">Было</th>
						<th scope="col">Станет</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $preview['diff'] as $row ) : ?>
						<tr class="ast__transfer-diff-row<?php echo $row['changed'] ? ' is-changed' : ''; ?>">
							<td class="ast__transfer-diff-label">
								<?php echo esc_html( $row['label'] ); ?>
								<code class="ast__transfer-diff-id"><?php echo esc_html( $row['id'] ); ?></code>
							</td>
							<td class="ast__transfer-diff-old">
								<?php if ( $row['old_code'] ) : ?>
									<code><?php echo esc_html( $row['old_display'] ); ?></code>
								<?php else : ?>
									<?php echo esc_html( $row['old_display'] ); ?>
								<?php endif; ?>
							</td>
							<td class="ast__transfer-diff-new">
								<?php if ( $row['new_code'] ) : ?>
									<code><?php echo esc_html( $row['new_display'] ); ?></code>
								<?php else : ?>
									<?php echo esc_html( $row['new_display'] ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( ! empty( $preview['warnings'] ) ) : ?>
				<div class="ast__transfer-warnings">
					<p><strong>Предупреждения:</strong></p>
					<ul>
						<?php foreach ( $preview['warnings'] as $warning ) : ?>
							<li><?php echo esc_html( $warning ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
			<div class="ast__transfer-actions">
				<button type="submit"
						class="button button-primary"
						name="action"
						value="<?php echo esc_attr( $actions['apply'] ); ?>"
						formaction="<?php echo esc_url( $admin_post_url ); ?>"
						formmethod="post"
						formnovalidate
						onclick="return confirm('Применить импорт настроек? Текущие переносимые поля будут изменены.');">
					Применить импорт
				</button>
				<a class="button"
					href="<?php echo esc_url( $page_url ); ?>">
					Отмена
				</a>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( null !== $backup ) : ?>
		<div class="ast__section ast__transfer-section ast__transfer-rollback">
			<h3 class="ast__section-title">Откат последнего replace</h3>
			<p class="description">
				Резервная копия от <?php echo esc_html( $backup['created_at_display'] ); ?>,
				пользователь #<?php echo esc_html( (string) $backup['user_id'] ); ?>,
				версия плагина <?php echo esc_html( '' !== $backup['plugin_version'] ? $backup['plugin_version'] : '—' ); ?>.
			</p>
			<input type="hidden"
					name="<?php echo esc_attr( $nonce_fields['rollback'] ); ?>"
					value="<?php echo esc_attr( $nonces['rollback'] ); ?>">
			<input type="hidden"
					name="confirm_rollback"
					value="1">
			<div class="ast__transfer-actions">
				<button type="submit"
						class="button button-link-delete"
						name="action"
						value="<?php echo esc_attr( $actions['rollback'] ); ?>"
						formaction="<?php echo esc_url( $admin_post_url ); ?>"
						formmethod="post"
						formnovalidate
						onclick="return confirm('Откатить настройки к состоянию до последнего replace?');">
					Откатить последний replace
				</button>
			</div>
		</div>
	<?php endif; ?>
</div>
