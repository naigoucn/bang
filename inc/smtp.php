<?php
/**
 * Bang · SMTP 发信（0.13.28）
 *
 * 后台「Bang 设置 → 邮件」里配好主机 / 端口 / 账号后打开开关，
 * phpmailer_init 接管 WordPress 的 PHPMailer：所有 wp_mail（友链申请通知等）
 * 都改走这台 SMTP 服务器。未配置或开关关闭时完全不碰 PHPMailer，
 * 行为与 WordPress 原生一致，本地预览与未配置站点零影响。
 *
 * @package Bang
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SMTP 是否真的可用：开关打开 + 主机非空。
 *
 * @return bool
 */
function bang_smtp_enabled() {
	if ( ! bang_opt( 'smtp_on' ) ) {
		return false;
	}
	return '' !== trim( (string) bang_opt( 'smtp_host' ) );
}

/**
 * 组装 PHPMailer 配置。两端（后台测试 / 真实 wp_mail）共用，保证测的就是发的。
 *
 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer 实例。
 */
function bang_smtp_configure( $phpmailer ) {
	/* 开关关闭时完全不碰 PHPMailer：即使之前存过主机配置也走 WP 默认发信 */
	if ( ! bang_smtp_enabled() ) {
		return;
	}
	$host = trim( (string) bang_opt( 'smtp_host' ) );
	if ( '' === $host ) {
		return;
	}
	$port = (int) bang_opt( 'smtp_port' );
	if ( $port < 1 || $port > 65535 ) {
		$port = 465;
	}
	$enc  = (string) bang_opt( 'smtp_encryption' );
	$user = trim( (string) bang_opt( 'smtp_user' ) );
	$pass = (string) bang_opt( 'smtp_pass' );
	$from = trim( (string) bang_opt( 'smtp_from' ) );
	$name = trim( (string) bang_opt( 'smtp_from_name' ) );

	$phpmailer->isSMTP();
	$phpmailer->Host       = $host;
	$phpmailer->Port       = $port;
	$phpmailer->SMTPAuth   = ( '' !== $user );
	$phpmailer->Username   = $user;
	$phpmailer->Password   = $pass;
	$phpmailer->SMTPSecure = ( 'starttls' === $enc ) ? 'tls' : ( ( 'none' === $enc ) ? '' : 'ssl' );
	/* 465 走隐式 TLS，必须开；25 / 587 明文或 STARTTLS 时留空 */
	$phpmailer->SMTPAutoTLS = ( 'none' !== $enc );

	if ( '' !== $from ) {
		$phpmailer->setFrom( $from, '' !== $name ? $name : get_bloginfo( 'name' ), false );
	} elseif ( '' !== $user && is_email( $user ) ) {
		$phpmailer->setFrom( $user, '' !== $name ? $name : get_bloginfo( 'name' ), false );
	} elseif ( '' !== $name ) {
		$phpmailer->FromName = $name;
	}
}
add_action( 'phpmailer_init', 'bang_smtp_configure' );

/**
 * 是否启用自定义发信模板。
 *
 * @return bool
 */
function bang_mail_tpl_enabled() {
	return (int) bang_opt( 'mail_tpl_on' ) > 0;
}

/**
 * 内置 HTML 邮件模板（后台留空时使用）。
 *
 * @return string
 */
function bang_mail_default_template() {
	return '<div style="max-width:600px;margin:0 auto;padding:32px;background:#fff;color:#111;'
		. 'font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;font-size:15px;line-height:1.8">'
		. '<div style="font-size:18px;font-weight:600;padding-bottom:16px;margin-bottom:24px;border-bottom:1px solid #eee">{{site}}</div>'
		. '<div>{{content}}</div>'
		. '<div style="margin-top:32px;padding-top:16px;border-top:1px solid #eee;font-size:12px;color:#888">{{site_url}} · {{date}}</div>'
		. '</div>';
}

/**
 * 给所有 wp_mail 套上 HTML 模板。
 * 占位符：{{site}} {{site_url}} {{subject}} {{content}} {{date}} {{year}}。
 * 纯文本正文会转义并把换行转成 <br>，已含 HTML 的正文原样保留。
 * 用 X-Bang-Tpl 头防重复包装。
 *
 * @param array $atts wp_mail 参数。
 * @return array
 */
function bang_mail_wrap_template( $atts ) {
	if ( ! bang_mail_tpl_enabled() ) {
		return $atts;
	}
	$headers = isset( $atts['headers'] ) ? $atts['headers'] : array();
	if ( is_array( $headers ) ) {
		foreach ( $headers as $h ) {
			if ( is_string( $h ) && 0 === stripos( $h, 'X-Bang-Tpl:' ) ) {
				return $atts;
			}
		}
	} elseif ( is_string( $headers ) && false !== stripos( $headers, 'X-Bang-Tpl:' ) ) {
		return $atts;
	}

	$tpl = trim( (string) bang_opt( 'mail_tpl_html' ) );
	if ( '' === $tpl ) {
		$tpl = bang_mail_default_template();
	}
	$subject = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';
	$message = isset( $atts['message'] ) ? (string) $atts['message'] : '';
	/* 站内邮件正文都是纯文本，转义后再换行转 <br>，避免破坏模板结构 */
	$content = ( strip_tags( $message ) !== $message ) ? $message : nl2br( esc_html( $message ) );

	$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	$map  = array(
		'{{site}}'     => esc_html( $site ),
		'{{site_url}}' => esc_html( home_url( '/' ) ),
		'{{subject}}'  => esc_html( $subject ),
		'{{content}}'  => $content,
		'{{date}}'     => esc_html( current_time( 'Y-m-d H:i:s' ) ),
		'{{year}}'     => esc_html( current_time( 'Y' ) ),
	);
	$atts['message'] = strtr( $tpl, $map );

	$headers         = is_array( $headers ) ? $headers : ( $headers ? array( $headers ) : array() );
	$headers[]       = 'Content-Type: text/html; charset=UTF-8';
	$headers[]       = 'X-Bang-Tpl: 1';
	$atts['headers'] = $headers;
	/* 供 phpmailer_init 里确认按 HTML 发送（header 之外的双保险） */
	$GLOBALS['bang_mail_tpl_active'] = 1;
	return $atts;
}
add_filter( 'wp_mail', 'bang_mail_wrap_template', 20 );

/**
 * 模板邮件切到 HTML 模式。
 *
 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer 实例。
 */
function bang_mail_tpl_phpmailer( $phpmailer ) {
	if ( ! empty( $GLOBALS['bang_mail_tpl_active'] ) ) {
		$phpmailer->isHTML( true );
		$GLOBALS['bang_mail_tpl_active'] = 0;
	}
}
add_action( 'phpmailer_init', 'bang_mail_tpl_phpmailer', 30 );

/**
 * 后台「测试发送」：用当前保存的配置发一封信给自己，直接回传成败与错误信息。
 * nonce + manage_options 双重校验，管理员之外一律拒绝。
 * 收件地址取后台「测试收件地址」，留空回退管理员邮箱（测试地址单独存，
 * 不写进 bang_options，避免污染设置表单的清洗流程）。
 */
function bang_smtp_test() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( '没有权限。' );
	}
	check_ajax_referer( 'bang_ajax', 'nonce' );

	if ( ! bang_smtp_enabled() ) {
		wp_send_json_error( '先打开「启用 SMTP 发信」并填写主机，再点测试。' );
	}
	/* 优先用测试框当场填的地址（nonce 已在上方校验），没填才回退已保存值 */
	$posted = isset( $_POST['to'] ) ? trim( (string) wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$to     = is_email( $posted ) ? sanitize_email( $posted ) : trim( (string) bang_opt( 'smtp_test_to' ) );
	if ( ! is_email( $to ) ) {
		$to = sanitize_email( (string) get_option( 'admin_email' ) );
	}
	if ( ! is_email( $to ) ) {
		wp_send_json_error( '收件地址无效，请在上方「测试收件地址」填一个能收信的邮箱。' );
	}

	global $phpmailer;
	if ( isset( $phpmailer ) && is_object( $phpmailer ) ) {
		$phpmailer->clearAllRecipients();
		$phpmailer->clearAttachments();
		$phpmailer->clearCustomHeaders();
		$phpmailer->ErrorInfo = '';
	}

	$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	$body = "这是一封来自「" . $site . "」的 SMTP 测试邮件。\n\n"
		. '收到它说明主题里的 SMTP 配置生效了：站内通知（例如友链申请）会用同一套配置发信。'
		. "\n\n发送时间：" . current_time( 'Y-m-d H:i:s' ) . "\n";

	$ok = wp_mail( $to, '[' . $site . '] SMTP 测试邮件', $body );
	if ( $ok ) {
		wp_send_json_success( array( 'message' => '测试邮件已发出，请查收 ' . $to . '（含垃圾箱）。' ) );
	}

	$err = '';
	if ( isset( $phpmailer ) && is_object( $phpmailer ) && ! empty( $phpmailer->ErrorInfo ) ) {
		$err = (string) $phpmailer->ErrorInfo;
	}
	wp_send_json_error( '发送失败：' . ( '' !== $err ? $err : '服务器拒绝了这次连接，请检查主机 / 端口 / 加密方式 / 授权码。' ) );
}
add_action( 'wp_ajax_bang_smtp_test', 'bang_smtp_test' );

/**
 * 后台「邮件」tab 底部的接线说明 + 测试发送（只读 + 一个按钮，不参与保存）。
 * 按钮读表单里的「测试收件地址」，保存设置后再点测试即可生效。
 */
function bang_smtp_panel() {
	$on    = bang_smtp_enabled();
	$host  = trim( (string) bang_opt( 'smtp_host' ) );
	$port  = (int) bang_opt( 'smtp_port' );
	$enc   = (string) bang_opt( 'smtp_encryption' );
	$user  = trim( (string) bang_opt( 'smtp_user' ) );
	$enct  = 'starttls' === $enc ? 'STARTTLS' : ( ( 'none' === $enc ) ? __( '不加密', 'bang' ) : 'SSL / TLS' );
	$statu = $on
		? sprintf( __( '当前生效：SMTP %s:%d（%s），登录账号 %s。站内所有 wp_mail 都走它。', 'bang' ), $host, $port, $enct, $user ? $user : '—' )
		: __( '当前生效：WordPress 默认发信（未启用 SMTP）。打开上面的开关并填好主机后才会接管。', 'bang' );

	$nonce = wp_create_nonce( 'bang_ajax' );

	return '<div class="bang-smtp-panel">'
		. '<h3>' . esc_html__( '接线说明', 'bang' ) . '</h3>'
		. '<p class="bang-f-d">' . esc_html( $statu ) . '</p>'
		. '<p class="bang-f-d">' . esc_html__( '端口与加密方式要成对：SSL 用 465，STARTTLS 用 587，不加密用 25。多数国内邮箱 / 企业邮箱要求在服务商后台先开通 SMTP 并生成「授权码」，把授权码填进「密码 / 授权码」。', 'bang' ) . '</p>'
		. '<p class="bang-f-d">' . esc_html__( '测试只发一封信，成功与否会立刻显示；失败信息里带有服务器返回的原因，按它调整配置即可。改了配置先点「保存设置」，再点测试。', 'bang' ) . '</p>'
		. '<p class="bang-smtp-actions">'
		. '<button type="button" class="button is-primary" id="bang-smtp-test-btn"' . ( $on ? '' : ' disabled' ) . '>'
		. esc_html__( '发送测试邮件', 'bang' ) . '</button>'
		. '<span class="bang-smtp-msg" id="bang-smtp-test-msg" role="status" aria-live="polite"></span>'
		. '</p>'
		. '<script>(function(){var b=document.getElementById("bang-smtp-test-btn");if(!b){return;}b.addEventListener("click",function(){'
		. 'var m=document.getElementById("bang-smtp-test-msg");var t=document.getElementById("bang-field-smtp_test_to");'
		. 'b.disabled=true;if(m){m.textContent="发送中…";m.className="bang-smtp-msg";}'
		. 'var fd=new FormData();fd.append("action","bang_smtp_test");fd.append("nonce",' . wp_json_encode( $nonce ) . ');'
		. 'fd.append("to",t?t.value:"");'
		. 'fetch(window.ajaxurl||"/wp-admin/admin-ajax.php",{method:"POST",credentials:"same-origin",body:fd})'
		. '.then(function(r){return r.json();}).then(function(res){b.disabled=false;'
		. 'if(!m){return;}if(res&&res.success){m.textContent=(res.data&&res.data.message)||"已发出";m.className="bang-smtp-msg is-ok";}'
		. 'else{m.textContent=(typeof res.data==="string"?res.data:(res.data&&res.data.message)||"发送失败");m.className="bang-smtp-msg is-err";}})'
		. '.catch(function(){b.disabled=false;if(m){m.textContent="网络异常，请重试";m.className="bang-smtp-msg is-err";}});});})();</script>'
		. '</div>';
}
