<?php
/**
 * 国内优化：屏蔽国内用户用不到的 WordPress 默认功能。
 *
 * 全部开关走 bang_opt()，在「Bang 设置 → 高级 → 国内优化」里配置。
 * 刻意不做三件事：
 * - 不禁用 REST API：主题自身的 bang/v1/*（足迹、音乐、SEO Agent、解锁上报）依赖它；
 * - 不改 WordPress 核心文件：主题升级不冲突；
 * - 不做 WebP / SVG / 编辑器增强：不属于「屏蔽」类，且 WP 5.8+ 已内置 WebP。
 *
 * @package Bang
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 移除前台非必需样式：核心区块库、Dashicons、经典主题样式。
 * 主题自带 blocks.css 与 SVG 图标，这些在前台用不到。
 */
function bang_optimize_styles() {
	if ( is_admin() ) {
		return;
	}
	if ( bang_opt( 'opt_block_css' ) ) {
		wp_dequeue_style( 'wp-block-library' );
		wp_dequeue_style( 'wp-block-library-theme' );
		wp_dequeue_style( 'global-styles' );
	}
	if ( bang_opt( 'opt_dashicons' ) ) {
		wp_dequeue_style( 'dashicons' );
	}
	if ( bang_opt( 'opt_classic_styles' ) ) {
		wp_dequeue_style( 'classic-theme-styles' );
	}
}

/**
 * 禁用 oEmbed 前端脚本（发现链接由 clean_wp_head 移除，这里再摘脚本兜底）。
 */
function bang_optimize_no_embed() {
	wp_deregister_script( 'wp-embed' );
}

/**
 * 拦截后台对 api.wordpress.org 的慢请求（国内通常超时 5 秒）。
 * version-check = PHP 版本检查（会连带隐藏核心更新提示）；
 * browse-happy = 浏览器版本检查；events = 仪表盘社区活动。
 *
 * @param mixed  $preempt 已有的短路值。
 * @param array  $args    请求参数。
 * @param string $url     请求地址。
 * @return mixed
 */
function bang_optimize_block_remote( $preempt, $args, $url ) {
	if ( ! is_admin() ) {
		return $preempt;
	}
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) || 'api.wordpress.org' !== $parts['host'] ) {
		return $preempt;
	}
	$path = isset( $parts['path'] ) ? $parts['path'] : '';
	$skip = (
		( bang_opt( 'opt_php_check' ) && false !== strpos( $path, '/core/version-check' ) )
		|| ( bang_opt( 'opt_browser_check' ) && false !== strpos( $path, '/core/browse-happy' ) )
		|| ( bang_opt( 'opt_admin_events' ) && false !== strpos( $path, '/events/' ) )
	);
	if ( $skip ) {
		return new WP_Error( 'bang_optimize_skipped', __( '国内优化：已屏蔽该后台远程请求。', 'bang' ) );
	}
	return $preempt;
}

/**
 * 移除仪表盘「WordPress 新闻 / 社区活动」小工具，从源头不发请求。
 */
function bang_optimize_dashboard() {
	if ( bang_opt( 'opt_admin_events' ) ) {
		remove_meta_box( 'dashboard_primary', 'dashboard', 'side' );
	}
}

/**
 * 修订版本保留数量：开启限制时返回 0，不保留历史版本。
 *
 * @param int $num 原保留数量。
 * @return int
 */
function bang_optimize_revisions( $num ) {
	return bang_opt( 'opt_revisions' ) ? 0 : $num;
}

/**
 * 停止向外部站点发送 Pingback / Trackback。
 *
 * @param array $links 待 ping 的链接（引用传入）。
 */
function bang_optimize_no_pings( &$links ) {
	$links = array();
}

/**
 * 关闭编辑器自动保存脚本（减少草稿写入与 autodraft 膨胀）。
 */
function bang_optimize_no_autosave() {
	wp_deregister_script( 'autosave' );
}

/**
 * 头像源替换：把 Gravatar 地址换成国内可访问的镜像。
 * 主题前台不使用 get_avatar，但后台评论列表与管理界面会用到。
 *
 * @param string $url 原头像地址。
 * @return string
 */
function bang_optimize_avatar( $url ) {
	$source = bang_opt( 'opt_avatar' );
	if ( ! $source || 'none' === $source ) {
		return $url;
	}
	$mirrors = array(
		'cravatar' => 'https://cravatar.cn/avatar/',
		'weavatar' => 'https://weavatar.com/avatar/',
		'v2ex'     => 'https://cdn.v2ex.com/gravatar/',
	);
	if ( ! isset( $mirrors[ $source ] ) ) {
		return $url;
	}
	return preg_replace( '#^https?://(?:[a-z0-9.-]*\.)?gravatar\.com/avatar/#i', $mirrors[ $source ], $url );
}

/**
 * 统一注册。挂 init 优先级 1，确保 bang_opt() 已能读到 options。
 */
function bang_optimize_init() {
	/* 前台清理 */
	add_action( 'wp_enqueue_scripts', 'bang_optimize_styles', 100 );
	if ( bang_opt( 'opt_embed' ) ) {
		add_action( 'init', 'bang_optimize_no_embed', 20 );
	}

	/* 后台提速 */
	if ( bang_opt( 'opt_translations' ) ) {
		add_filter( 'translations_api', '__return_false' );
	}
	add_filter( 'pre_http_request', 'bang_optimize_block_remote', 10, 3 );
	add_action( 'wp_dashboard_setup', 'bang_optimize_dashboard', 99 );
	if ( bang_opt( 'opt_admin_bar' ) ) {
		add_filter( 'show_admin_bar', '__return_false' );
	}

	/* 功能限制 */
	add_filter( 'wp_revisions_to_keep', 'bang_optimize_revisions' );
	if ( bang_opt( 'opt_autosave' ) ) {
		add_action( 'wp_print_scripts', 'bang_optimize_no_autosave', 100 );
	}
	if ( bang_opt( 'opt_trackback' ) ) {
		add_action( 'pre_ping', 'bang_optimize_no_pings' );
		add_filter( 'pings_open', '__return_false' );
	}
	if ( bang_opt( 'opt_xmlrpc' ) ) {
		add_filter( 'xmlrpc_enabled', '__return_false' );
	}
	if ( bang_opt( 'opt_core_update' ) ) {
		add_filter( 'automatic_updater_disabled', '__return_true' );
	}
	if ( bang_opt( 'opt_file_edit' ) && ! defined( 'DISALLOW_FILE_EDIT' ) ) {
		define( 'DISALLOW_FILE_EDIT', true );
	}

	/* 头像服务 */
	add_filter( 'get_avatar_url', 'bang_optimize_avatar' );
}
add_action( 'init', 'bang_optimize_init', 1 );
