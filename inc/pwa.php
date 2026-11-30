<?php
/**
 * Bang · PWA（渐进式 Web 应用）
 *
 * 设计原则（与主题现有架构对齐）：
 *  - 不新增物理文件到站点根目录：manifest.json / sw.js 由 rewrite + query var
 *    在 template_redirect 里动态输出。sw.js 的 URL 路径就是站点根，
 *    scope 天然覆盖全站，不需要 Service-Worker-Allowed 头。
 *  - Service Worker 只缓存「静态资源」（css/js/图片/字体），并且用
 *    stale-while-revalidate；**HTML 页面、wp-json、admin-ajax 一律不缓存**。
 *    主题用 Swup 无刷新导航 + 服务端下发登录态，缓存 HTML 会导致换页拿到旧内容、
 *    登录态错乱，这是 PWA 接入本主题最容易踩的坑。
 *  - 静态资源 URL 带 filemtime 的 ?ver=，升级即换 URL，缓存不会命中旧文件；
 *    缓存名再带 BANG_VERSION 兜底，activate 时清掉旧缓存。
 *  - 所有配置并进单一 bang_options；密钥类信息一个都不下发。
 *
 * @package Bang
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PWA 是否启用（总开关）。关闭时 manifest/SW 仍可访问但内容为最小空壳，
 * 前端不注册 SW、不显示安装入口。
 */
function bang_pwa_on() {
	return bang_opt( 'pwa_on' ) ? true : false;
}

/**
 * 应用图标：后台 PWA 图标 → 站点图标（Favicon）→ 站点 Logo → 主题内置兜底。
 */
function bang_pwa_icon_url() {
	$icon = trim( (string) bang_opt( 'pwa_icon_url' ) );
	if ( '' === $icon ) {
		$icon = trim( (string) bang_opt( 'site_icon_url' ) );
	}
	if ( '' === $icon && function_exists( 'get_site_icon_url' ) ) {
		$icon = (string) get_site_icon_url( 512 );
	}
	if ( '' === $icon ) {
		$icon = trim( (string) bang_opt( 'logo_url' ) );
	}
	return $icon ? esc_url_raw( $icon ) : '';
}

/**
 * manifest 数据。名称/短名留空回退站点名与首段。
 */
function bang_pwa_manifest_data() {
	$name      = trim( (string) bang_opt( 'pwa_name' ) );
	$short     = trim( (string) bang_opt( 'pwa_short_name' ) );
	$site_name = get_bloginfo( 'name' );
	if ( '' === $name ) {
		$name = $site_name;
	}
	if ( '' === $short ) {
		$short = $name;
	}
	$theme = trim( (string) bang_opt( 'pwa_theme_color' ) );
	$bg    = trim( (string) bang_opt( 'pwa_bg_color' ) );
	if ( '' === $theme ) {
		$theme = '#ffffff';
	}
	if ( '' === $bg ) {
		$bg = '#ffffff';
	}

	$data = array(
		'name'             => $name,
		'short_name'       => $short,
		'description'      => get_bloginfo( 'description' ),
		'lang'             => get_bloginfo( 'language' ),
		'start_url'        => home_url( '/' ),
		'scope'            => home_url( '/' ),
		'display'          => 'standalone',
		'orientation'      => 'portrait',
		'background_color' => $bg,
		'theme_color'      => $theme,
	);

	$icon = bang_pwa_icon_url();
	if ( $icon ) {
		/* 两个尺寸各一条：192 用 any 保证不被裁剪，512 用 any maskable 兼顾安卓自适应图标。
		   单张图浏览器按需缩放；用户若要精细控制可在后台传专门的 PWA 图标。 */
		$data['icons'] = array(
			array(
				'src'     => $icon,
				'sizes'   => '192x192',
				'type'    => 'image/png',
				'purpose' => 'any',
			),
			array(
				'src'     => $icon,
				'sizes'   => '512x512',
				'type'    => 'image/png',
				'purpose' => 'any maskable',
			),
		);
	}

	return apply_filters( 'bang_pwa_manifest', $data );
}

/**
 * register rewrite：/manifest.json 与 /sw.js 指向 query var。
 */
function bang_pwa_add_rules() {
	add_rewrite_rule( '^manifest\.json$', 'index.php?bang_pwa=manifest', 'top' );
	add_rewrite_rule( '^sw\.js$', 'index.php?bang_pwa=sw', 'top' );
}
add_action( 'init', 'bang_pwa_add_rules', 5 );

function bang_pwa_query_vars( $vars ) {
	$vars[] = 'bang_pwa';
	return $vars;
}
add_filter( 'query_vars', 'bang_pwa_query_vars' );

/* 规则只在版本变化后软刷新一次，不写 .htaccess，nginx / IIS 下同样生效 */
function bang_pwa_maybe_flush() {
	if ( (string) get_option( 'bang_pwa_rules_v' ) !== (string) BANG_VERSION ) {
		flush_rewrite_rules( false );
		update_option( 'bang_pwa_rules_v', BANG_VERSION, false );
	}
}
add_action( 'init', 'bang_pwa_maybe_flush', 20 );

/**
 * Service Worker 脚本（nowdoc：JS 里的 $ 不被 PHP 解释）。
 * __OFFLINE__ / __CACHE__ 两个占位符在输出时替换。
 */
function bang_pwa_sw_source() {
	return <<<'JS'
'use strict';
var CACHE = '__CACHE__';
var OFFLINE = __OFFLINE__;

self.addEventListener('install', function (e) {
  self.skipWaiting();
});

self.addEventListener('activate', function (e) {
  e.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.map(function (k) {
        /* 只清本主题的旧缓存，不碰其它应用 */
        if (k.indexOf('bang-pwa-') === 0 && k !== CACHE) { return caches.delete(k); }
        return null;
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

/* 只认同源静态资源；HTML / REST / 后台 / 登录注册 / 用户中心全部放行给网络 */
function staticAsset(url) {
  if (url.origin !== self.location.origin) { return false; }
  var p = url.pathname.toLowerCase();
  if (p.indexOf('/wp-json/') === 0 || p.indexOf('/wp-admin/') === 0) { return false; }
  if (p.indexOf('admin-ajax.php') !== -1) { return false; }
  if (p.indexOf('/login') === 0 || p.indexOf('/user') === 0 || p.indexOf('/wp-login') === 0) { return false; }
  return /\.(css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf|eot)(\?|$)/i.test(url.href);
}

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') { return; }
  /* 导航与 HTML 一律走网络：Swup 换页 + 服务端登录态必须拿实时内容 */
  if (req.mode === 'navigate') { return; }
  var accept = req.headers.get('accept') || '';
  if (accept.indexOf('text/html') !== -1) { return; }
  var url;
  try { url = new URL(req.url); } catch (err) { return; }
  if (!OFFLINE || !staticAsset(url)) { return; }

  e.respondWith(
    caches.match(req).then(function (hit) {
      var network = fetch(req).then(function (res) {
        if (res && res.ok && res.type === 'basic') {
          var copy = res.clone();
          caches.open(CACHE).then(function (c) { c.put(req, copy); });
        }
        return res;
      });
      if (hit) {
        /* stale-while-revalidate：先给缓存，后台静默更新 */
        network.catch(function () {});
        return hit;
      }
      return network.catch(function () { return Response.error(); });
    })
  );
});
JS;
}

/**
 * template_redirect：输出 manifest.json / sw.js。
 */
function bang_pwa_serve() {
	$mode = get_query_var( 'bang_pwa' );
	if ( 'manifest' !== $mode && 'sw' !== $mode ) {
		return;
	}

	if ( 'manifest' === $mode ) {
		nocache_headers();
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		echo wp_json_encode( bang_pwa_manifest_data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* SW 脚本：允许根目录 scope（双保险），且强制不缓存保证升级即时生效 */
	nocache_headers();
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Service-Worker-Allowed: /' );
	$offline = bang_opt( 'pwa_offline_on' ) ? 'true' : 'false';
	$sw      = bang_pwa_sw_source();
	$sw      = str_replace(
		array( '__CACHE__', '__OFFLINE__' ),
		array( 'bang-pwa-' . BANG_VERSION, $offline ),
		$sw
	);
	echo $sw; // phpcs:ignore WordPress.Security.EscapeOutput
	exit;
}
add_action( 'template_redirect', 'bang_pwa_serve' );

/**
 * head meta：manifest 链接、主题色、iOS 独立模式与状态栏。
 */
function bang_pwa_head() {
	if ( ! bang_pwa_on() ) {
		return;
	}
	$theme = trim( (string) bang_opt( 'pwa_theme_color' ) );
	if ( '' === $theme ) {
		$theme = '#ffffff';
	}
	$icon = bang_pwa_icon_url();
	$name = trim( (string) bang_opt( 'pwa_name' ) );
	if ( '' === $name ) {
		$name = get_bloginfo( 'name' );
	}
	echo '<link rel="manifest" href="' . esc_url( home_url( '/manifest.json' ) ) . '">' . "\n";
	echo '<meta name="theme-color" content="' . esc_attr( $theme ) . '">' . "\n";
	echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
	echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
	echo '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
	echo '<meta name="apple-mobile-web-app-title" content="' . esc_attr( $name ) . '">' . "\n";
	if ( $icon ) {
		echo '<link rel="apple-touch-icon" href="' . esc_url( $icon ) . '">' . "\n";
	}
}
add_action( 'wp_head', 'bang_pwa_head', 2 );

/**
 * 前端配置：并进 bang_user_config（由 functions.php localize 到 bangUser）。
 */
function bang_pwa_user_config( $config ) {
	$config['pwa'] = array(
		'on'    => bang_pwa_on() ? 1 : 0,
		'swUrl' => esc_url_raw( home_url( '/sw.js' ) ),
	);
	return $config;
}
add_filter( 'bang_user_config', 'bang_pwa_user_config' );
