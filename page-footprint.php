<?php
/**
 * 足迹页（页面 slug: footprint）
 *
 * 展示去过的地方：单色极简高德地图（白底浅灰轮廓 + 全屏查看）。
 * 地图点第一次点击显示地点与关联文章，再次点击用 Swup 展开文章。
 * 足迹内容在后台「足迹」菜单添加；地图坐标取点后填入即可。
 * 数据以 JSON 内嵌，首屏无需额外请求；刷新时走 bang/v1/footprints。
 *
 * @package Bang
 */

get_header();

$bang_fp_on    = (int) bang_opt( 'footprint_on' );
$bang_fp_rows  = function_exists( 'bang_fp_query' ) ? bang_fp_query() : array();
$bang_fp_stats = function_exists( 'bang_fp_stats' ) ? bang_fp_stats() : array(
	'footprints' => 0,
	'provinces'  => 0,
	'cities'     => 0,
);

/* 内嵌给前端地图用：只带必要字段 */
$bang_fp_json = array();
$bang_fp_by_year = array(); /* 右侧按年卡片：年份 => 行索引列表 */
foreach ( $bang_fp_rows as $bang_i => $bang_r ) {
	$bang_fp_json[] = array(
		'id'      => $bang_r['id'],
		'name'    => $bang_r['name'],
		'desc'    => $bang_r['desc'],
		'city'    => $bang_r['city'],
		'province'=> $bang_r['province'],
		'address' => $bang_r['address'],
		'type'    => $bang_r['type'],
		'visited' => $bang_r['visited'],
		'lng'     => $bang_r['lng'],
		'lat'     => $bang_r['lat'],
		'cover'   => $bang_r['cover'],
		'article'       => $bang_r['article'],
		'article_title' => $bang_r['article_title'],
		'article_cover' => $bang_r['article_cover'],
		'article_date'  => $bang_r['article_date'],
		'gallery_count' => count( $bang_r['gallery'] ),
		/* 首屏内嵌缩略图数组：供地图卡片多图堆叠展示（只带 medium URL，控制体积） */
		'gallery'       => array_map( function ( $bang_g ) {
			return array( 'url' => $bang_g['url'], 'full' => $bang_g['full'] );
		}, $bang_r['gallery'] ),
	);
	/* 到访日期取年份；缺省用关联文章年份，再兜底「未标注」 */
	$bang_year = '';
	if ( preg_match( '/^(\d{4})/', (string) $bang_r['visited'], $bang_ym ) ) {
		$bang_year = $bang_ym[1];
	} elseif ( preg_match( '/^(\d{4})/', (string) $bang_r['article_date'], $bang_ym ) ) {
		$bang_year = $bang_ym[1];
	}
	if ( '' === $bang_year ) {
		$bang_year = 'undated';
	}
	if ( ! isset( $bang_fp_by_year[ $bang_year ] ) ) {
		$bang_fp_by_year[ $bang_year ] = array();
	}
	$bang_fp_by_year[ $bang_year ][] = $bang_i;
}
krsort( $bang_fp_by_year ); /* 年份倒序：最近的在前 */
$bang_fp_embed = wp_json_encode( $bang_fp_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
/* 防 </script> 逃逸：转义尖括号与 & */
$bang_fp_embed = str_replace( array( '<', '>', '&' ), array( '\u003C', '\u003E', '\u0026' ), (string) $bang_fp_embed );

bang_page_open(
	'足迹',
	$bang_fp_stats['footprints'] ? sprintf( '%d 处足迹 · %d 个省份 · %d 座城市', $bang_fp_stats['footprints'], $bang_fp_stats['provinces'], $bang_fp_stats['cities'] ) : '走过的地方，会在这里留下坐标',
	'bang-footprint-page'
);
?>

<?php if ( ! $bang_fp_on ) : ?>
	<p class="bang-page-empty"><?php esc_html_e( '足迹地图未开启，可在后台「Bang 设置 → 足迹地图」打开。', 'bang' ); ?></p>
<?php elseif ( ! $bang_fp_rows ) : ?>
	<p class="bang-page-empty"><?php esc_html_e( '还没有足迹，去后台「足迹」添加第一处吧。', 'bang' ); ?></p>
<?php else : ?>
	<div class="bang-fp-layout">
	<div class="bang-fp-main">
	<div class="bang-fp-map-wrap" data-bang-fp-map>
		<div class="bang-fp-panel bang-fp-panel--2d is-on" data-bang-fp-panel="2d">
			<div class="bang-fp-amap" id="bang-fp-amap"></div>
			<p class="bang-fp-map-tip" data-bang-fp-tip hidden></p>
		</div>
		<div class="bang-fp-dock" role="toolbar" aria-label="<?php esc_attr_e( '地图工具', 'bang' ); ?>">
			<button class="bang-fp-dock-btn" type="button" data-bang-fp-fit><?php echo bang_icon( 'map-pin', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?><span><?php esc_html_e( '全部足迹', 'bang' ); ?></span></button>
			<button class="bang-fp-dock-btn" type="button" data-bang-fp-locate-me aria-label="<?php esc_attr_e( '获取当前位置', 'bang' ); ?>" title="<?php esc_attr_e( '获取当前位置', 'bang' ); ?>">
				<span class="bang-fp-locate-ico"><?php echo bang_icon( 'focus', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="bang-fp-locate-label"><?php esc_html_e( '我的位置', 'bang' ); ?></span>
			</button>
			<button class="bang-fp-dock-btn" type="button" data-bang-fp-full aria-label="<?php esc_attr_e( '全屏查看地图', 'bang' ); ?>" title="<?php esc_attr_e( '全屏查看地图', 'bang' ); ?>">
				<span class="bang-fp-full-in"><?php echo bang_icon( 'maximize', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="bang-fp-full-out"><?php echo bang_icon( 'minimize', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="bang-fp-full-label"><?php esc_html_e( '全屏', 'bang' ); ?></span>
			</button>
		</div>
	</div>
	</div><?php /* .bang-fp-main */ ?>

	<aside class="bang-fp-years" aria-label="<?php esc_attr_e( '按年足迹', 'bang' ); ?>">
		<h2 class="bang-fp-years-title"><?php esc_html_e( '按年足迹', 'bang' ); ?></h2>
		<?php foreach ( $bang_fp_by_year as $bang_y => $bang_idxs ) : ?>
		<section class="bang-fp-year">
			<h3 class="bang-fp-year-label"><?php echo 'undated' === $bang_y ? esc_html__( '未标注时间', 'bang' ) : esc_html( $bang_y ); ?></h3>
			<ul class="bang-fp-year-list">
				<?php foreach ( $bang_idxs as $bang_idx ) : $bang_r = $bang_fp_rows[ $bang_idx ]; ?>
				<li>
					<button class="bang-fp-year-item" type="button" data-bang-fp-idx="<?php echo (int) $bang_idx; ?>">
						<span class="bang-fp-year-city"><?php echo esc_html( $bang_r['city'] ? $bang_r['city'] : $bang_r['name'] ); ?></span>
						<span class="bang-fp-year-date"><?php echo esc_html( $bang_r['visited'] ? $bang_r['visited'] : $bang_r['article_date'] ); ?></span>
					</button>
				</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php endforeach; ?>
	</aside>
	</div><?php /* .bang-fp-layout */ ?>

	<script type="application/json" id="bang-fp-data"><?php echo $bang_fp_embed; // phpcs:ignore WordPress.Security.EscapeOutput -- 已做 </script> 转义 ?></script>
<?php endif; ?>

<?php
bang_page_close();
get_footer();
