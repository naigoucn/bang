<?php
/**
 * 分类页（页面 slug: categories）
 *
 * 全部分类一张网格卡片：封面取该分类最新文章的首图（无图用主题插画），
 * 左下只留分类名；hover 展开白框内嵌灰容器，展示该分类最多 3 篇文章首图堆叠 +
 * 分类名 + 文章数；点进卡片即到该分类的归档流。
 *
 * @package Naigou
 */

get_header();

$bang_cats = get_categories( array( 'hide_empty' => true, 'orderby' => 'term_id', 'order' => 'ASC' ) );
$bang_stats = bang_site_stats();

bang_page_open(
	'分类',
	$bang_stats['cats'] ? sprintf( '%d 个分类 · %d 篇文章', $bang_stats['cats'], $bang_stats['posts'] ) : '还没有发布文章',
	'bang-cats-page'
);
?>
<?php if ( $bang_cats ) : ?>
	<div class="bang-cats-grid">
		<?php foreach ( $bang_cats as $bang_cat ) :
			$bang_cat_posts = get_posts(
				array(
					'cat'           => $bang_cat->term_id,
					'post_status'   => 'publish',
					'numberposts'   => 3,
					'no_found_rows' => true,
				)
			);
			$bang_latest_id = $bang_cat_posts ? $bang_cat_posts[0]->ID : 0;
			$bang_img_ids   = $bang_latest_id ? bang_post_images( $bang_latest_id ) : array();
			/* 展开面板：取该分类最多 3 篇文章的首图做堆叠展示 */
			$bang_stack = array();
			foreach ( $bang_cat_posts as $bang_sp ) {
				$bang_sp_imgs = bang_post_images( $bang_sp->ID );
				if ( $bang_sp_imgs ) {
					$bang_stack[] = array( 'img' => $bang_sp_imgs[0], 'post' => $bang_sp->ID );
				}
			}
			$bang_first     = function_exists( 'mb_substr' ) ? mb_substr( $bang_cat->name, 0, 1, 'UTF-8' ) : substr( $bang_cat->name, 0, 1 );
			?>
			<a class="bang-cat-card" href="<?php echo esc_url( get_category_link( $bang_cat->term_id ) ); ?>">
				<span class="bang-cat-visual<?php echo ( ! $bang_img_ids && ! $bang_latest_id ) ? ' is-empty' : ''; ?>" aria-hidden="true">
					<?php
					if ( $bang_img_ids ) {
						echo bang_image_html( $bang_img_ids[0], 'medium', $bang_latest_id ); // phpcs:ignore WordPress.Security.EscapeOutput
					} elseif ( $bang_latest_id ) {
						echo bang_art_for( $bang_latest_id ); // phpcs:ignore WordPress.Security.EscapeOutput
					} else {
						echo esc_html( $bang_first );
					}
					?>
				</span>
				<span class="bang-cat-main">
					<span class="bang-cat-name"><?php echo esc_html( $bang_cat->name ); ?></span>
				</span>
				<span class="bang-cat-reveal" aria-hidden="true">
					<span class="bang-cat-reveal-box">
						<span class="bang-cat-reveal-stack">
							<?php if ( $bang_stack ) : ?>
								<?php foreach ( $bang_stack as $bang_si ) : ?>
									<span class="bang-cat-reveal-thumb"><?php echo bang_image_html( $bang_si['img'], 'thumbnail', $bang_si['post'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
								<?php endforeach; ?>
							<?php else : ?>
								<span class="bang-cat-reveal-thumb is-empty"><?php echo esc_html( $bang_first ); ?></span>
							<?php endif; ?>
						</span>
						<span class="bang-cat-reveal-name"><?php echo esc_html( $bang_cat->name ); ?></span>
						<span class="bang-cat-reveal-badge"><?php echo (int) $bang_cat->count; ?> 篇文章</span>
					</span>
				</span>
			</a>
		<?php endforeach; ?>
	</div>
<?php else : ?>
	<p class="bang-page-empty">这里还空着，写点什么就会出现。</p>
<?php endif; ?>
<?php
bang_page_close();
get_footer();
