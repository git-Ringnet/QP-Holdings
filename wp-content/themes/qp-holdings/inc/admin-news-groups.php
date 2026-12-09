<?php
/**
 * Tin tức → Nhóm trên trang Tin tức (yêu cầu 12/2026).
 *
 * Quản trị tự sắp xếp, đổi tên (VI/EN/ZH), chọn danh mục và ẩn/hiện từng nhóm
 * trên trang Tin tức mà không cần sửa code. Lưu ở option `qp_news_groups`;
 * chưa lưu thì dùng qp_holdings_news_groups_default() (inc/dynamic-news.php).
 * Nhóm đang bật nhưng chưa có bài vẫn tự ẩn ngoài website.
 *
 * @package QP_Holdings
 */

defined( 'ABSPATH' ) || exit;

const QP_NEWS_GROUPS_OPTION = 'qp_news_groups';
const QP_NEWS_GROUPS_PAGE   = 'qp-news-groups';
const QP_NEWS_GROUPS_CAP    = 'edit_others_posts';

add_action(
	'admin_menu',
	static function (): void {
		$hook = add_submenu_page(
			'edit.php?post_type=qp_news',
			'Nhóm trên trang Tin tức',
			'Nhóm trên trang Tin tức',
			QP_NEWS_GROUPS_CAP,
			QP_NEWS_GROUPS_PAGE,
			'qp_holdings_news_groups_render_page'
		);
		if ( $hook ) {
			add_action( 'admin_print_scripts-' . $hook, static fn() => wp_enqueue_script( 'jquery-ui-sortable' ) );
		}
	}
);

/**
 * Danh mục tiếng Việt (bỏ bản EN/ZH) để chọn vào nhóm.
 *
 * @return array<string, WP_Term> slug => term
 */
function qp_holdings_news_groups_vi_terms(): array {
	$terms = get_terms(
		array(
			'taxonomy'   => 'qp_news_category',
			'hide_empty' => false,
			'orderby'    => 'name',
			'lang'       => '',
		)
	);
	$out = array();
	if ( ! is_array( $terms ) ) {
		return $out;
	}
	foreach ( $terms as $t ) {
		if ( preg_match( '/-(en|zh)$/', $t->slug ) ) {
			continue;
		}
		if ( function_exists( 'pll_get_term_language' ) ) {
			$lang = (string) pll_get_term_language( (int) $t->term_id );
			if ( '' !== $lang && 'vi' !== $lang ) {
				continue;
			}
		}
		$out[ $t->slug ] = $t;
	}
	return $out;
}

/** Số bài tiếng Việt đã đăng thuộc các danh mục của nhóm (tính cả bài lỡ gắn bản EN/ZH của danh mục). */
function qp_holdings_news_groups_post_count( array $slugs ): int {
	if ( ! $slugs ) {
		return 0;
	}
	$all = array();
	foreach ( $slugs as $slug ) {
		array_push( $all, $slug, $slug . '-en', $slug . '-zh' );
	}
	$q = new WP_Query(
		array(
			'post_type'      => 'qp_news',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'lang'           => '',
			'tax_query'      => array( array( 'taxonomy' => 'qp_news_category', 'field' => 'slug', 'terms' => $all ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_query'     => array( array( 'key' => '_qp_translation_lang', 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	return (int) $q->found_posts;
}

/** Lưu / khôi phục mặc định. */
add_action(
	'admin_post_qp_news_groups_save',
	static function (): void {
		if ( ! current_user_can( QP_NEWS_GROUPS_CAP ) ) {
			wp_die( 'Bạn không có quyền sửa mục này.', 403 );
		}
		check_admin_referer( 'qp_news_groups_save' );

		$back = add_query_arg( array( 'post_type' => 'qp_news', 'page' => QP_NEWS_GROUPS_PAGE ), admin_url( 'edit.php' ) );

		if ( isset( $_POST['qp_reset'] ) ) {
			delete_option( QP_NEWS_GROUPS_OPTION );
			do_action( 'litespeed_purge_all' );
			wp_safe_redirect( add_query_arg( 'qp_msg', 'reset', $back ) );
			exit;
		}

		$valid_slugs = array_keys( qp_holdings_news_groups_vi_terms() );
		$rows        = isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? wp_unslash( $_POST['groups'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$groups      = array();
		$used_keys   = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$titles = array();
			foreach ( array( 'vi', 'en', 'zh' ) as $lang ) {
				$titles[ $lang ] = sanitize_text_field( (string) ( $row['titles'][ $lang ] ?? '' ) );
			}
			if ( '' === $titles['vi'] ) {
				continue; // Dòng không có tên tiếng Việt = bỏ (cũng là cách xoá nhóm).
			}

			// Giữ mã nhóm cũ để link "Xem tất cả" (?group=...) không đổi; nhóm mới lấy theo tên.
			$key = sanitize_title( (string) ( $row['key'] ?? '' ) );
			if ( '' === $key ) {
				$key = sanitize_title( remove_accents( $titles['vi'] ) );
			}
			$base = $key ?: 'nhom';
			$key  = $base;
			for ( $i = 2; isset( $used_keys[ $key ] ); $i++ ) {
				$key = $base . '-' . $i;
			}
			$used_keys[ $key ] = true;

			$slugs = array_values( array_intersect( array_map( 'strval', (array) ( $row['slugs'] ?? array() ) ), $valid_slugs ) );

			$groups[] = array(
				'key'     => $key,
				'titles'  => $titles,
				'slugs'   => $slugs,
				'enabled' => ! empty( $row['enabled'] ),
			);
		}

		update_option( QP_NEWS_GROUPS_OPTION, $groups, false );
		do_action( 'litespeed_purge_all' );
		wp_safe_redirect( add_query_arg( 'qp_msg', 'saved', $back ) );
		exit;
	}
);

/** Một dòng nhóm trong bảng (cũng dùng làm mẫu cho nút "Thêm nhóm" với $row_id = __ROW__). */
function qp_holdings_news_groups_row( string $row_id, array $group, array $terms, ?int $count ): void {
	$name  = 'groups[' . $row_id . ']';
	$slugs = (array) ( $group['slugs'] ?? array() );
	?>
	<tr class="qp-ng-row">
		<td class="qp-ng-handle" title="Kéo để đổi thứ tự">
			<span class="dashicons dashicons-menu"></span>
			<button type="button" class="button-link qp-ng-up" aria-label="Lên trên"><span class="dashicons dashicons-arrow-up-alt2"></span></button>
			<button type="button" class="button-link qp-ng-down" aria-label="Xuống dưới"><span class="dashicons dashicons-arrow-down-alt2"></span></button>
		</td>
		<td>
			<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( ! empty( $group['enabled'] ) ); ?>> Hiện</label>
			<?php if ( null !== $count ) : ?>
				<p class="description"><?php echo $count ? esc_html( $count . ' bài' ) : '<span class="qp-ng-empty">Chưa có bài → tự ẩn</span>'; // phpcs:ignore ?></p>
			<?php endif; ?>
		</td>
		<td class="qp-ng-titles">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( (string) ( $group['key'] ?? '' ) ); ?>">
			<?php foreach ( array( 'vi' => 'VI', 'en' => 'EN', 'zh' => 'ZH' ) as $lang => $label ) : ?>
				<label><span><?php echo esc_html( $label ); ?></span>
					<input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[titles][<?php echo esc_attr( $lang ); ?>]" value="<?php echo esc_attr( (string) ( $group['titles'][ $lang ] ?? '' ) ); ?>"<?php echo 'vi' === $lang ? ' required placeholder="Bắt buộc"' : ' placeholder="Để trống = dùng tên tiếng Việt"'; ?>>
				</label>
			<?php endforeach; ?>
			<?php if ( ! empty( $group['key'] ) ) : ?>
				<p class="description">Mã nhóm: <code><?php echo esc_html( (string) $group['key'] ); ?></code></p>
			<?php endif; ?>
		</td>
		<td class="qp-ng-cats">
			<?php foreach ( $terms as $slug => $t ) : ?>
				<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[slugs][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $slugs, true ) ); ?>> <?php echo esc_html( $t->name ); ?> <span class="count">(<?php echo (int) $t->count; ?>)</span></label>
			<?php endforeach; ?>
		</td>
		<td><button type="button" class="button-link button-link-delete qp-ng-remove">Xoá</button></td>
	</tr>
	<?php
}

function qp_holdings_news_groups_render_page(): void {
	if ( ! current_user_can( QP_NEWS_GROUPS_CAP ) ) {
		return;
	}
	$terms    = qp_holdings_news_groups_vi_terms();
	$groups   = qp_holdings_news_groups_config();
	$is_saved = is_array( get_option( QP_NEWS_GROUPS_OPTION ) );
	$msg      = sanitize_key( $_GET['qp_msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification

	$grouped = array();
	foreach ( $groups as $g ) {
		$grouped = array_merge( $grouped, (array) $g['slugs'] );
	}
	$ungrouped = array_diff_key( $terms, array_flip( $grouped ) );
	?>
	<div class="wrap qp-ng">
		<h1>Nhóm trên trang Tin tức</h1>
		<?php if ( 'saved' === $msg ) : ?>
			<div class="notice notice-success is-dismissible"><p>Đã lưu. Trang Tin tức đã cập nhật.</p></div>
		<?php elseif ( 'reset' === $msg ) : ?>
			<div class="notice notice-success is-dismissible"><p>Đã khôi phục 6 nhóm mặc định.</p></div>
		<?php endif; ?>

		<p>Mỗi nhóm là một khối trên trang Tin tức, hiện theo thứ tự từ trên xuống (kéo biểu tượng <span class="dashicons dashicons-menu"></span> hoặc bấm mũi tên để đổi chỗ).
			Bài thuộc bất kỳ danh mục nào được tick sẽ nằm trong nhóm. <strong>Nhóm chưa có bài tự ẩn</strong>; bỏ tick "Hiện" để ẩn hẳn dù có bài.
			Cần thêm danh mục mới: <a href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=qp_news_category&post_type=qp_news' ) ); ?>">Danh mục tin tức</a>.</p>
		<?php if ( ! $is_saved ) : ?>
			<p class="description">Đang dùng cấu hình mặc định.</p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="qp_news_groups_save">
			<?php wp_nonce_field( 'qp_news_groups_save' ); ?>

			<table class="widefat striped qp-ng-table">
				<thead><tr><th class="qp-ng-handle">Thứ tự</th><th>Hiển thị</th><th>Tên nhóm</th><th>Danh mục trong nhóm</th><th></th></tr></thead>
				<tbody id="qp-ng-body">
					<?php
					foreach ( $groups as $i => $g ) {
						qp_holdings_news_groups_row( 'g' . $i, $g, $terms, qp_holdings_news_groups_post_count( (array) $g['slugs'] ) );
					}
					?>
				</tbody>
			</table>
			<template id="qp-ng-template"><?php qp_holdings_news_groups_row( '__ROW__', array( 'enabled' => true ), $terms, null ); ?></template>

			<p><button type="button" class="button" id="qp-ng-add">+ Thêm nhóm</button></p>

			<?php if ( $ungrouped ) : ?>
				<p class="description">Danh mục chưa thuộc nhóm nào (bài chỉ thuộc các danh mục này sẽ không hiện trên trang Tin tức):
					<?php echo esc_html( implode( ', ', array_map( static fn( $t ) => $t->name . ' (' . $t->count . ')', $ungrouped ) ) ); ?></p>
			<?php endif; ?>

			<p class="submit">
				<?php submit_button( 'Lưu thay đổi', 'primary', 'qp_save', false ); ?>
				<?php if ( $is_saved ) : ?>
					<button type="submit" name="qp_reset" value="1" class="button" onclick="return confirm('Khôi phục 6 nhóm mặc định? Các thay đổi đã lưu sẽ mất.');">Khôi phục mặc định</button>
				<?php endif; ?>
			</p>
		</form>
	</div>
	<style>
		.qp-ng-table td { vertical-align: top; }
		.qp-ng-handle { width: 70px; cursor: move; white-space: nowrap; }
		.qp-ng-handle .button-link { cursor: pointer; }
		.qp-ng-titles label { display: flex; gap: 6px; align-items: center; margin-bottom: 4px; }
		.qp-ng-titles label span { width: 24px; font-weight: 600; }
		.qp-ng-cats { columns: 2 220px; }
		.qp-ng-cats label { display: block; break-inside: avoid; margin-bottom: 3px; }
		.qp-ng-cats .count, .qp-ng-empty { color: #8c8f94; }
		.qp-ng-row.ui-sortable-helper { background: #fff; box-shadow: 0 2px 8px rgba(0,0,0,.15); }
	</style>
	<script>
	jQuery(function ($) {
		var $body = $('#qp-ng-body'), n = 0;
		$body.sortable({ handle: '.qp-ng-handle', axis: 'y' });
		$body.on('click', '.qp-ng-up', function () { var $r = $(this).closest('tr'); $r.prev().before($r); });
		$body.on('click', '.qp-ng-down', function () { var $r = $(this).closest('tr'); $r.next().after($r); });
		$body.on('click', '.qp-ng-remove', function () {
			if (confirm('Xoá nhóm này khỏi trang Tin tức? (Bài và danh mục không bị xoá.)')) { $(this).closest('tr').remove(); }
		});
		$('#qp-ng-add').on('click', function () {
			var html = document.getElementById('qp-ng-template').innerHTML.replace(/__ROW__/g, 'new' + (n++));
			$body.append(html);
			$body.find('tr:last input[type=text]:first').trigger('focus');
		});
	});
	</script>
	<?php
}
