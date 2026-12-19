<?php
/**
 * 首页幻灯片（PC 端）
 *
 * 一屏一卡：左侧标题 / 摘要 / 行动按钮，右侧整幅封面。
 * 数据默认从已发布文章里随机取若干篇；后台「常规」可切到手动指定 ID，
 * 也可以用 bang_slide_ids / bang_slides 两个过滤器整段接管（自定义内容）。
 *
 * @package Naigou
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 幻灯片要展示的文章 ID。
 *
 * @return int[]
 */
function bang_slide_ids() {
	$mode = (string) bang_opt( 'slides_mode' );
	if ( ! in_array( $mode, array( 'random', 'manual', 'html', 'items', 'off' ), true ) ) {
		$mode = 'random';
	}
	if ( 'off' === $mode || 'html' === $mode || 'items' === $mode ) {
		return array();
	}

	$ids = array();
	if ( 'manual' === $mode ) {
		$raw = (string) bang_opt( 'slides_posts' );
		foreach ( preg_split( '/[\s,，]+/u', $raw ) as $chunk ) {
			$id = absint( $chunk );
			if ( $id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		/* 手动列表里可能混着草稿 / 已删除的 ID，只留真正发布的文章 */
		$ids = array_values(
			array_filter(
				$ids,
				function ( $id ) {
					$post = get_post( $id );
					return $post && 'publish' === $post->post_status && 'post' === $post->post_type;
				}
			)
		);
	}

	/* 随机模式，或手动列表全无效时兜底：随机取几篇，首页永远有内容可放 */
	if ( ! $ids ) {
		$count = (int) bang_opt( 'slides_count' );
		$count = max( 1, min( 8, $count > 0 ? $count : 5 ) );
		$ids   = get_posts(
			array(
				'numberposts'         => $count,
				'post_status'         => 'publish',
				'post_type'           => 'post',
				'orderby'             => 'rand',
				'fields'              => 'ids',
				'suppress_filters'    => true,
				'ignore_sticky_posts' => true,
			)
		);
	}

	return apply_filters( 'bang_slide_ids', array_map( 'intval', $ids ) );
}

/**
 * 幻灯片摘要：比卡片略长，超长补省略号。
 */
function bang_slide_excerpt( $post_id ) {
	$text = get_post_field( 'post_excerpt', $post_id );
	if ( ! $text ) {
		$text = wp_strip_all_tags( strip_shortcodes( (string) get_post_field( 'post_content', $post_id ) ) );
	}
	$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
	if ( mb_strlen( $text, 'UTF-8' ) > 92 ) {
		$text = mb_substr( $text, 0, 92, 'UTF-8' ) . '…';
	}
	return $text;
}

/**
 * 幻灯片封面：真实图片优先，没有图片就用主题内联插画。
 */
function bang_slide_media( $post_id, $eager = false ) {
	$ids = bang_post_images( $post_id );
	if ( $ids ) {
		return bang_image_html( $ids[0], 'large', $post_id, $eager );
	}
	return bang_art_for( $post_id );
}

/**
 * 自定义 HTML 幻灯片条目。
 *
 * 从 slides_html 设置里按 <section class="bang-slide-custom">…</section> 拆出每张，
 * 允许整段 HTML 自行绘制版式（图片、渐变、按钮等），不再套用文章标题+封面模板。
 * data-title 属性可给屏读 / aria 用标题，缺省用「自定义幻灯片 N」。
 *
 * @return array[]
 */
function bang_slides_custom() {
	$raw = (string) bang_opt( 'slides_html' );
	if ( '' === trim( $raw ) ) {
		return array();
	}
	$items = array();
	if ( preg_match_all( '/<section\b[^>]*\bclass\s*=\s*["\'][^"\']*\bbang-slide-custom\b[^"\']*["\'][^>]*>(.*?)<\/section>/is', $raw, $matches ) ) {
		foreach ( $matches[1] as $i => $inner ) {
			$title = '自定义幻灯片 ' . ( $i + 1 );
			if ( preg_match( '/\bdata-title\s*=\s*["\']([^"\']*)["\']/i', $matches[0][ $i ], $tm ) && '' !== trim( $tm[1] ) ) {
				$title = trim( $tm[1] );
			}
			$items[] = array(
				'id'     => 0,
				'url'    => '',
				'title'  => $title,
				'custom' => $inner,
			);
		}
	}
	return $items;
}

/**
 * 自选幻灯片条目：解析 slides_items（JSON），逐条生成前台所需结构。
 *
 * type=post   从文章带入标题 / 摘要 / 封面 / 链接，后台留空的字段才用文章的；
 *             分类与标签同样取自文章，前台版式与文章幻灯片完全一致。
 * type=custom 完全使用后台填写的图片、标题、描述与链接。
 *
 * @return array[]
 */
function bang_slides_items() {
	$raw = (string) bang_opt( 'slides_items' );
	if ( '' === trim( $raw ) ) {
		return array();
	}
	$decoded = json_decode( $raw, true );
	if ( ! is_array( $decoded ) ) {
		return array();
	}
	$items = array();
	foreach ( $decoded as $i => $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$type    = isset( $row['type'] ) && 'custom' === $row['type'] ? 'custom' : 'post';
		$post_id = absint( isset( $row['post_id'] ) ? $row['post_id'] : 0 );
		$title   = isset( $row['title'] ) ? sanitize_text_field( $row['title'] ) : '';
		$desc    = isset( $row['desc'] ) ? sanitize_text_field( $row['desc'] ) : '';
		$link    = isset( $row['link'] ) ? esc_url_raw( $row['link'] ) : '';
		$image   = isset( $row['image'] ) ? esc_url_raw( $row['image'] ) : '';
		$topic   = '';
		$tag     = '';

		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post && 'publish' !== $post->post_status ) {
			$post = null;
		}
		if ( 'post' === $type && $post ) {
			if ( '' === $title ) { $title = get_the_title( $post_id ); }
			if ( '' === $desc )  { $desc  = bang_slide_excerpt( $post_id ); }
			if ( '' === $link )  { $link  = get_permalink( $post_id ); }
			if ( '' === $image ) {
				$pids = function_exists( 'bang_post_images' ) ? bang_post_images( $post_id ) : array();
				if ( $pids ) {
					$image = wp_get_attachment_image_url( $pids[0], 'large' );
				}
			}
			$topic = bang_topic( $post_id );
			$tags  = get_the_tags( $post_id );
			$tag   = ( $tags && ! is_wp_error( $tags ) ) ? $tags[0]->name : '';
			if ( $tag && mb_strtolower( $tag, 'UTF-8' ) === mb_strtolower( $topic, 'UTF-8' ) ) {
				$tag = '';
			}
		}

		if ( '' === $title ) { $title = '无标题'; }
		if ( '' === $link )  { $link  = home_url( '/' ); }

		if ( '' !== $image ) {
			$media = '<img src="' . esc_url( $image ) . '" alt="' . esc_attr( $title ) . '"' . ( 0 === $i ? ' fetchpriority="high"' : ' loading="lazy"' ) . '>';
		} else {
			/* 无图兜底：沿用文章幻灯片的主题内置插画，自定义条目用递增偏移换一个花样 */
			$media = bang_art_for( $post_id ? $post_id : 1000 + $i );
		}

		$items[] = array(
			'id'      => $post_id,
			'url'     => $link,
			'title'   => $title,
			'excerpt' => $desc,
			'topic'   => $topic,
			'tag'     => $tag,
			'media'   => $media,
		);
	}
	return $items;
}

/**
 * 幻灯片数据。过滤器 bang_slides 可直接传入自定义条目数组。
 *
 * @return array[]
 */
function bang_slides() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}

	$mode = (string) bang_opt( 'slides_mode' );
	$custom_items = bang_slides_items();

	/* 自选列表非空即自动优先于「自动 / 手动」；显式选择「自选」模式也走这里。
	   html / off 两种模式仍按原逻辑处理，保持兼容。 */
	if ( 'off' !== $mode && 'html' !== $mode && ( 'items' === $mode || $custom_items ) ) {
		$cache = apply_filters( 'bang_slides', $custom_items );
		return $cache;
	}

	/* 自定义 HTML 模式：整张幻灯片由 slides_html 里的标记绘制 */
	if ( 'html' === $mode ) {
		$cache = apply_filters( 'bang_slides', bang_slides_custom() );
		return $cache;
	}

	$items = array();
	$ids   = bang_slide_ids();
	/* 一次预热幻灯片图片，避免每张各查一次附件（N+1） */
	if ( $ids && function_exists( 'bang_prime_post_images' ) ) {
		bang_prime_post_images( $ids );
	}
	/* 一次预热文章本体与分类/标签关系，避免 foreach 里 get_post / get_the_category N+1 */
	if ( $ids && function_exists( 'bang_prime_posts' ) ) {
		bang_prime_posts( $ids );
	}
	if ( $ids && function_exists( 'bang_prime_post_terms' ) ) {
		bang_prime_post_terms( $ids );
	}
	foreach ( $ids as $index => $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || 'post' !== $post->post_type ) {
			continue;
		}

		$title = get_the_title( $post_id );
		$tags  = get_the_tags( $post_id );
		$topic = bang_topic( $post_id );
		$tag   = ( $tags && ! is_wp_error( $tags ) ) ? $tags[0]->name : '';
		/* 分类与标签同名时只留一个，避免出现「日常 · 日常」 */
		if ( $tag && mb_strtolower( $tag, 'UTF-8' ) === mb_strtolower( $topic, 'UTF-8' ) ) {
			$tag = '';
		}

		$items[] = array(
			'id'      => (int) $post_id,
			'url'     => get_permalink( $post_id ),
			'title'   => $title ? $title : '无标题',
			'excerpt' => bang_slide_excerpt( $post_id ),
			'topic'   => $topic,
			'tag'     => $tag,
			'media'   => bang_slide_media( $post_id, 0 === $index ),
		);
	}

	$cache = apply_filters( 'bang_slides', $items );
	return $cache;
}

/**
 * 输出轮播 HTML。没有条目时返回空串，首页直接不留空档。
 */
function bang_slides_html() {
	$items = bang_slides();
	if ( empty( $items ) ) {
		return '';
	}

	$total = count( $items );
	$html  = '<section class="bang-slides" id="bang-slides" data-interval="6000" aria-roledescription="carousel" aria-label="精选文章">';
	$html .= '<div class="bang-slides-track">';

	foreach ( $items as $i => $item ) {
		/* 通过 bang_slides 过滤器注入的第三方条目可能缺键或不是数组，统一补默认，避免前台 Notice */
		if ( ! is_array( $item ) ) { $item = array(); }
		$item = array_merge(
			array( 'id' => 0, 'url' => '', 'title' => '', 'excerpt' => '', 'topic' => '', 'tag' => '', 'media' => '' ),
			$item
		);
		$active = ( 0 === $i );
		$label  = ( $i + 1 ) . ' / ' . $total;

		$title_attr = '' !== $item['title'] ? ' data-title="' . esc_attr( $item['title'] ) . '"' : '';
		$html .= '<article class="bang-slide' . ( $active ? ' is-active' : '' ) . '" data-id="' . esc_attr( $item['id'] ) . '"' . $title_attr
			. ' aria-label="' . esc_attr( $label ) . '"'
			. ( $active ? '' : ' aria-hidden="true" inert' ) . '>';

		/* 自定义 HTML 幻灯片：整张由用户标记绘制，不套 body / media 模板 */
		if ( isset( $item['custom'] ) && '' !== $item['custom'] ) {
			$html .= $item['custom']; // phpcs:ignore WordPress.Security.EscapeOutput -- 仅 unfiltered_html 管理员可原样保存，其余角色已被 wp_kses_post 过滤
			$html .= '</article>';
			continue;
		}

		/* 左：分类 / 标题 / 摘要 / 按钮 + 箭头（作者头像与昵称已去掉） */
		$html .= '<div class="bang-slide-body">';

		if ( ! empty( $item['topic'] ) || ! empty( $item['tag'] ) ) {
			$html .= '<p class="bang-slide-kicker"><span>' . esc_html( $item['topic'] ) . '</span>';
			if ( $item['tag'] ) {
				$html .= '<span class="dot"></span><span>' . esc_html( $item['tag'] ) . '</span>';
			}
			$html .= '</p>';
		}

		$html .= '<h2 class="bang-slide-title"><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a></h2>';
		if ( $item['excerpt'] ) {
			$html .= '<p class="bang-slide-desc">' . esc_html( $item['excerpt'] ) . '</p>';
		}

		$html .= '<div class="bang-slide-bottom">';
		$html .= '<a class="bang-slide-more" href="' . esc_url( $item['url'] ) . '" aria-label="' . esc_attr( '阅读更多：' . $item['title'] ) . '"><span>阅读更多</span>'
			. bang_icon( 'arrow-right', 16 ) . '</a>';
		$html .= '<div class="bang-slide-ctrl">';
		$html .= '<button class="bang-slide-arrow" type="button" data-slide="prev" aria-label="上一张">'
			. bang_icon( 'prev', 18 ) . '</button>';
		$html .= '<button class="bang-slide-arrow" type="button" data-slide="next" aria-label="下一张">'
			. bang_icon( 'next', 18 ) . '</button>';
		$html .= '</div></div></div>';

		/* 右：整幅封面 */
		$html .= '<a class="bang-slide-media" href="' . esc_url( $item['url'] ) . '" tabindex="-1" aria-hidden="true">';
		$html .= $item['media']; // phpcs:ignore WordPress.Security.EscapeOutput -- 已由 bang_image_html / bang_art_for 输出安全标记
		$html .= '</a>';

		$html .= '</article>';
	}

	$html .= '</div>';

	/* 站点 logo：补舞台左上角留白，固定不随切张移动；手机端幻灯片是图上浮层，CSS 隐藏 */
	$bang_slide_logo = bang_logo_html( 'bang-slide-logo', 44, get_bloginfo( 'name' ) );
	if ( $bang_slide_logo ) {
		$html .= '<a class="bang-slide-brand" href="' . esc_url( home_url( '/' ) ) . '" aria-label="' . esc_attr__( '返回首页', 'bang' ) . '">' . $bang_slide_logo . '</a>';
	}

	/* 屏读播报：切张时更新，视觉上不显示 */
	$html .= '<p class="bang-slides-live" aria-live="polite" data-slide-live></p>';
	$html .= '</section>';

	return $html;
}
