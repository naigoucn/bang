<?php
/**
 * Bang · SEO Agent 接口
 *
 * 让 AI Agent 用独立的 X-Bang-SEO-Token 读取 / 更新 SEO：
 *   GET  /wp-json/bang/v1/seo          读取站点 SEO 当前值与可写字段
 *   POST /wp-json/bang/v1/seo          更新站点 SEO 设置（白名单字段）
 *   POST /wp-json/bang/v1/seo/post     更新单篇文章的 SEO（描述 / 标题 / 封面）
 *   POST /wp-json/bang/v1/seo/token    生成 / 重置 Token（仅管理员，nonce 鉴权）
 *
 * 开关、Token、限流都与发布器完全独立；Token 只存哈希，明文仅在后台生成时显示一次。
 * 所有写入字段都走白名单 + 清洗，未知字段一律忽略。
 *
 * @package Bang
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BANG_SEO_AGENT_TOKEN_KEY' ) ) {
	define( 'BANG_SEO_AGENT_TOKEN_KEY', 'bang_seo_agent_token_hash' );
}

/**
 * 站点级 SEO 可写字段白名单：key => 清洗类型。
 *
 * @return array
 */
function bang_seo_agent_fields() {
	return array(
		'seo_home_title'   => 'text',
		'seo_home_desc'    => 'textarea',
		'title_sep'        => 'text',
		'seo_keywords'     => 'text',
		'seo_canonical'    => 'checkbox',
		'seo_og'           => 'checkbox',
		'seo_twitter'      => 'checkbox',
		'seo_jsonld'       => 'checkbox',
		'og_default_image' => 'url',
		'twitter_site'     => 'text',
		'noindex_search'   => 'checkbox',
		'noindex_archive'  => 'checkbox',
		'noindex_404'      => 'checkbox',
		'google_verify'    => 'text',
		'bing_verify'      => 'text',
		'baidu_verify'     => 'text',
	);
}

/* -------------------------------------------------------------------------
 * Token：独立生成 / 校验，与发布器不共用
 * ---------------------------------------------------------------------- */

/**
 * 生成新的 SEO Agent Token，明文只返回一次，库里只存哈希。
 *
 * @return string 明文 Token。
 */
function bang_seo_agent_new_token() {
	$token = bin2hex( random_bytes( 32 ) );
	update_option( BANG_SEO_AGENT_TOKEN_KEY, hash( 'sha256', $token ) );
	return $token;
}

/**
 * 从请求里取出 SEO Token：优先 X-Bang-SEO-Token，其次 Authorization Bearer。
 * 为兼容早期只填了发布器 Token 的站长，也接受 X-Bang-Token。
 *
 * @param WP_REST_Request $request 请求。
 * @return string
 */
function bang_seo_agent_token_from_request( $request ) {
	$header = $request->get_header( 'X-Bang-SEO-Token' );
	if ( ! $header ) {
		$header = $request->get_header( 'X-Bang-Token' );
	}
	if ( ! $header ) {
		$header = $request->get_header( 'Authorization' );
		if ( $header && 0 === stripos( $header, 'Bearer ' ) ) {
			$header = substr( $header, 7 );
		}
	}
	return is_string( $header ) ? trim( $header ) : '';
}

/**
 * 开关 + Token 恒定时间比对。
 *
 * @param WP_REST_Request $request 请求。
 * @return bool|WP_Error
 */
function bang_seo_agent_permission( $request ) {
	if ( ! bang_opt( 'seo_agent_on' ) ) {
		return false;
	}
	$stored = (string) get_option( BANG_SEO_AGENT_TOKEN_KEY, '' );
	if ( '' === $stored ) {
		return false;
	}
	$provided = bang_seo_agent_token_from_request( $request );
	if ( '' === $provided ) {
		return false;
	}
	return hash_equals( $stored, hash( 'sha256', $provided ) );
}

/**
 * 频率限制：同一 Token 每分钟最多 N 次。
 *
 * @param string $token_hash Token 哈希，作为限流键的一部分。
 * @return bool true = 放行
 */
function bang_seo_agent_rate_ok( $token_hash ) {
	$limit = (int) bang_opt( 'seo_agent_rate' );
	if ( $limit < 1 ) {
		$limit = 30;
	}
	$key   = 'bang_seo_agent_rate_' . substr( $token_hash, 0, 16 );
	$count = (int) get_transient( $key );
	if ( $count >= $limit ) {
		return false;
	}
	set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
	return true;
}

/**
 * 读取当前站点 SEO 值（仅白名单字段）。
 *
 * @return array
 */
function bang_seo_agent_values() {
	$opts = bang_options();
	$out  = array();
	foreach ( bang_seo_agent_fields() as $key => $type ) {
		$out[ $key ] = isset( $opts[ $key ] ) ? $opts[ $key ] : '';
	}
	return $out;
}

/**
 * GET /bang/v1/seo：读当前值 + 字段类型说明，Agent 据此决定改什么。
 *
 * @param WP_REST_Request $request 请求。
 * @return WP_REST_Response
 */
function bang_seo_agent_rest_read( $request ) {
	return new WP_REST_Response(
		array(
			'ok'     => true,
			'fields' => bang_seo_agent_fields(),
			'values' => bang_seo_agent_values(),
			'tips'   => 'POST /wp-json/bang/v1/seo 只传要改的字段；checkbox 传 1/0；未传字段保持原值。',
		),
		200
	);
}

/**
 * 按类型清洗 Agent 提交的字段值。
 *
 * @param mixed  $value 原始值。
 * @param string $type  字段类型。
 * @return mixed
 */
function bang_seo_agent_clean( $value, $type ) {
	if ( 'checkbox' === $type ) {
		return empty( $value ) ? 0 : 1;
	}
	$value = is_scalar( $value ) ? (string) $value : '';
	if ( 'textarea' === $type ) {
		return sanitize_textarea_field( $value );
	}
	if ( 'url' === $type ) {
		return esc_url_raw( $value );
	}
	return sanitize_text_field( $value );
}

/**
 * POST /bang/v1/seo：更新站点级 SEO 设置。
 *
 * @param WP_REST_Request $request 请求。
 * @return WP_REST_Response
 */
function bang_seo_agent_rest_update( $request ) {
	$stored = (string) get_option( BANG_SEO_AGENT_TOKEN_KEY, '' );
	if ( ! bang_seo_agent_rate_ok( $stored ) ) {
		return new WP_REST_Response(
			array( 'ok' => false, 'code' => 'rate_limited', 'msg' => '操作过于频繁，请稍后再试。' ),
			429
		);
	}

	$opts    = bang_options();
	$changed = array();
	foreach ( bang_seo_agent_fields() as $key => $type ) {
		$param = $request->get_param( $key );
		if ( null === $param ) {
			continue;
		}
		$opts[ $key ] = bang_seo_agent_clean( $param, $type );
		$changed[]    = $key;
	}
	if ( ! $changed ) {
		return new WP_REST_Response(
			array( 'ok' => false, 'code' => 'invalid', 'msg' => '没有可更新的字段（只接受白名单内的字段）。' ),
			400
		);
	}

	update_option( BANG_OPTION_KEY, $opts );

	return new WP_REST_Response(
		array(
			'ok'      => true,
			'changed' => $changed,
			'values'  => bang_seo_agent_values(),
		),
		200
	);
}

/**
 * POST /bang/v1/seo/post：更新单篇文章的 SEO 字段。
 *
 * description 同时写 post_excerpt 与 bang_ai_excerpt，这样无论
 * 「AI 摘要」开关是否开启，前台 meta / og / Twitter / JSON-LD 都能拿到。
 *
 * @param WP_REST_Request $request 请求。
 * @return WP_REST_Response
 */
function bang_seo_agent_rest_post( $request ) {
	$stored = (string) get_option( BANG_SEO_AGENT_TOKEN_KEY, '' );
	if ( ! bang_seo_agent_rate_ok( $stored ) ) {
		return new WP_REST_Response(
			array( 'ok' => false, 'code' => 'rate_limited', 'msg' => '操作过于频繁，请稍后再试。' ),
			429
		);
	}

	$id   = absint( $request->get_param( 'id' ) );
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'post' !== $post->post_type ) {
		return new WP_REST_Response(
			array( 'ok' => false, 'code' => 'not_found', 'msg' => '文章不存在或不是 post 类型。' ),
			404
		);
	}

	$update  = array( 'ID' => $id );
	$changed = array();

	$excerpt = trim( (string) $request->get_param( 'excerpt' ) );
	if ( '' !== $excerpt ) {
		$excerpt                = sanitize_text_field( mb_substr( $excerpt, 0, 200, 'UTF-8' ) );
		$update['post_excerpt'] = $excerpt;
		update_post_meta( $id, 'bang_ai_excerpt', $excerpt );
		$changed[] = 'excerpt';
	}

	$title = trim( (string) $request->get_param( 'title' ) );
	if ( '' !== $title ) {
		$update['post_title'] = sanitize_text_field( mb_substr( $title, 0, 120, 'UTF-8' ) );
		$changed[]            = 'title';
	}

	$attachment_id = 0;
	$thumb         = trim( (string) $request->get_param( 'featured_image' ) );
	if ( '' !== $thumb ) {
		/* 复用发布器的图片安全校验（SSRF 白名单 + IP 校验），避免重复实现 */
		if ( function_exists( 'bang_publisher_image_url_safe' ) && ! bang_publisher_image_url_safe( $thumb ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'code' => 'invalid_image', 'msg' => 'featured_image 必须是可公开访问的 http(s) 图片直链。' ),
				400
			);
		}
		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$sideload = media_sideload_image( esc_url_raw( $thumb ), $id, $post->post_title, 'id' );
		if ( is_wp_error( $sideload ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'code' => 'image_failed', 'msg' => $sideload->get_error_message() ),
				500
			);
		}
		$attachment_id = (int) $sideload;
		set_post_thumbnail( $id, $attachment_id );
		$changed[] = 'featured_image';
	}

	if ( ! $changed ) {
		return new WP_REST_Response(
			array( 'ok' => false, 'code' => 'invalid', 'msg' => '至少要传 excerpt / title / featured_image 之一。' ),
			400
		);
	}

	if ( count( $update ) > 1 ) {
		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'code' => 'update_failed', 'msg' => $result->get_error_message() ),
				500
			);
		}
	}

	return new WP_REST_Response(
		array(
			'ok'             => true,
			'id'             => $id,
			'link'           => get_permalink( $id ),
			'changed'        => $changed,
			'featured_media' => $attachment_id,
		),
		200
	);
}

/**
 * POST /bang/v1/seo/token：生成 / 重置 SEO Token（仅管理员）。
 *
 * @param WP_REST_Request $request 请求。
 * @return WP_REST_Response
 */
function bang_seo_agent_reset_token( $request ) {
	return new WP_REST_Response(
		array(
			'ok'    => true,
			'token' => bang_seo_agent_new_token(),
			'msg'   => '请立即复制保存，此 Token 只显示这一次。',
		),
		200
	);
}

/**
 * 读取主题内附带的指令 md 全文（后台面板直接展示 / 复制）。
 *
 * @param string $file md 文件名。
 * @return string
 */
function bang_seo_agent_doc( $file ) {
	$allowed = array( 'Bang-AI发布指令.md', 'Bang-SEO指令.md' );
	if ( ! in_array( $file, $allowed, true ) ) {
		return '';
	}
	$path = get_template_directory() . '/agent-docs/' . $file;
	if ( ! file_exists( $path ) ) {
		return '';
	}
	$text = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	return false === $text ? '' : $text;
}

/**
 * 后台「SEO」tab 的 SEO Agent 面板：接口地址 + 状态 + 独立 Token + 指令全文。
 *
 * @return string
 */
function bang_seo_agent_panel() {
	$on        = bang_opt( 'seo_agent_on' );
	$has_token = '' !== (string) get_option( BANG_SEO_AGENT_TOKEN_KEY, '' );
	$endpoint  = esc_url( rest_url( 'bang/v1/seo' ) );
	$token_ep  = esc_url( rest_url( 'bang/v1/seo/token' ) );

	$status = ! $on
		? '未开启（请先在上方打开「SEO Agent 接口」）'
		: ( $has_token ? '已开启 · 已配置 Token' : '已开启 · 尚未生成 Token' );

	$html = '<div class="bang-pub-panel bang-seo-agent-panel" data-bang-seo-agent-panel>'
		. '<h3>' . esc_html__( 'SEO Agent 接口（AI Agent 优化 SEO）', 'bang' ) . '</h3>'
		. '<p class="bang-f-d">' . esc_html__( '开启后，把下面的指令交给 AI Agent，它就能用独立 Token 读取并优化站点 SEO 与文章描述。Token 只在服务端保存哈希，重置后旧 Token 立即失效。', 'bang' ) . '</p>'
		. '<p class="bang-f-d"><b>' . esc_html__( '接口地址：', 'bang' ) . '</b><code>' . $endpoint . '</code></p>'
		. '<p class="bang-f-d"><b>' . esc_html__( '当前状态：', 'bang' ) . '</b>' . esc_html( $status ) . '</p>'
		. '<p><button type="button" class="button" data-bang-seo-token>'
		. ( $has_token ? esc_html__( '重置 Token', 'bang' ) : esc_html__( '生成 Token', 'bang' ) ) . '</button>'
		. ' <span data-bang-seo-status></span></p>'
		. '<div data-bang-seo-secret hidden><p class="bang-f-d">' . esc_html__( '复制下面的 Token 填进指令里的 <你的 Token>，只显示这一次：', 'bang' ) . '</p>'
		. '<input type="text" readonly class="bang-f-input" data-bang-seo-value></div>';

	$docs = array(
		'Bang-AI发布指令.md' => __( '指令一：AI 自动发布', 'bang' ),
		'Bang-SEO指令.md'    => __( '指令二：SEO 优化', 'bang' ),
	);
	foreach ( $docs as $file => $label ) {
		$text = bang_seo_agent_doc( $file );
		$html .= '<details class="bang-seo-doc"><summary>' . esc_html( $label ) . '（' . esc_html__( '展开 / 复制全文', 'bang' ) . '）</summary>'
			. '<p class="bang-f-d"><button type="button" class="button button-small" data-bang-seo-copy="' . esc_attr( $file ) . '">'
			. esc_html__( '复制全文', 'bang' ) . '</button> <span data-bang-seo-copy-status="' . esc_attr( $file ) . '"></span></p>'
			. '<textarea readonly class="bang-f-input bang-seo-doc-text" rows="16" data-bang-seo-doc="' . esc_attr( $file ) . '">'
			. esc_textarea( $text ) . '</textarea>'
			. '</details>';
	}
	$html .= '<p class="bang-f-d">' . esc_html__( '调用说明：', 'bang' ) . '<code>POST ' . $token_ep . '</code> '
		. esc_html__( '带 wp_rest nonce 可生成 Token；三个业务接口统一用请求头 X-Bang-SEO-Token。', 'bang' ) . '</p>'
		. '</div>';

	return $html;
}

/* -------------------------------------------------------------------------
 * REST 路由
 * ---------------------------------------------------------------------- */

add_action( 'rest_api_init', 'bang_seo_agent_rest_routes' );
function bang_seo_agent_rest_routes() {
	register_rest_route(
		'bang/v1',
		'/seo',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'bang_seo_agent_rest_read',
				'permission_callback' => 'bang_seo_agent_permission',
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'bang_seo_agent_rest_update',
				'permission_callback' => 'bang_seo_agent_permission',
			),
		)
	);
	register_rest_route(
		'bang/v1',
		'/seo/post',
		array(
			'methods'             => 'POST',
			'callback'            => 'bang_seo_agent_rest_post',
			'permission_callback' => 'bang_seo_agent_permission',
		)
	);
	register_rest_route(
		'bang/v1',
		'/seo/token',
		array(
			'methods'             => 'POST',
			'callback'            => 'bang_seo_agent_reset_token',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		)
	);
}
