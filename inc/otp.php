<?php
/**
 * Log in with a mobile number and an OTP (customers, on the website).
 *
 * - The customer types their 10-digit mobile number, we send a 6-digit code by SMS, they type it and are logged in.
 * - A number we have never seen gets a new customer account. Pharmacy, rider and staff accounts never log in this
 *   way — they keep email + password.
 * - "Website only" (the default) hides it inside the dawa4u phone apps, which keep their usual log-in.
 * - SMS goes through Fast2SMS, MSG91 or 2Factor (set in WooCommerce → dawa4u partners → Mobile OTP log-in).
 *   Until one is set up, nothing changes on the site.
 *
 * Codes are kept only as a hash, last 5 minutes and allow 5 tries. Sending is limited per number, per IP and per day
 * so nobody can run up the SMS bill.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'D4U_OTP_LEN', 6 );
define( 'D4U_OTP_TTL', 5 * MINUTE_IN_SECONDS ); // a code works for 5 minutes
define( 'D4U_OTP_TRIES', 5 );                     // wrong tries before the code stops working
define( 'D4U_OTP_GAP', 30 );                      // seconds before "send again"
define( 'D4U_OTP_PER_PHONE', 5 );                 // codes per number per hour
define( 'D4U_OTP_PER_IP', 15 );                   // codes per IP address per hour

/* ------------------------------------------------------------------ settings */

function d4u_otp_opt( $key = '' ) {
	$o = wp_parse_args(
		(array) get_option( 'd4u_otp', array() ),
		array(
			'provider' => '',     // '', fast2sms, msg91, 2factor
			'key'      => '',
			'template' => '',     // MSG91 template ID, or 2Factor template name
			'where'    => 'web',  // web = website only, all = website and the phone apps
			'daily'    => 300,    // most codes sent in a day (all numbers together)
		)
	);
	if ( defined( 'D4U_SMS_KEY' ) ) {
		$o['key'] = (string) D4U_SMS_KEY;
	}
	return $key ? $o[ $key ] : $o;
}

function d4u_otp_on() {
	return in_array( d4u_otp_opt( 'provider' ), array( 'fast2sms', 'msg91', '2factor' ), true ) && '' !== d4u_otp_opt( 'key' )
		&& ( 'msg91' !== d4u_otp_opt( 'provider' ) || '' !== d4u_otp_opt( 'template' ) );
}

function d4u_otp_web_only() {
	return 'all' !== d4u_otp_opt( 'where' );
}

/** The dawa4u phone/desktop apps add "dawa4uApp/<name>" to the user agent. */
function d4u_otp_from_app() {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore
	return (bool) preg_match( '#dawa4uApp/#', $ua );
}

/* ------------------------------------------------------------------ SMS */

/**
 * Send the code. Returns true or a WP_Error with a message for the admin log.
 *
 * Fast2SMS:            Quick SMS (route q, no DLT set-up needed); or, with an OTP template ID, their OTP API (needs DLT).
 * MSG91 SendOTP v5:     your DLT-approved OTP template (template ID); we pass our own code in "otp".
 * 2Factor:              /API/V1/{key}/SMS/{number}/{code}/{template name}.
 */
function d4u_otp_sms( $phone, $code ) {
	$o    = d4u_otp_opt();
	$args = array( 'timeout' => 10 );
	switch ( $o['provider'] ) {
		case 'fast2sms':
			if ( '' !== $o['template'] ) {
				// OTP API with your OTP template ID (needs DLT sender + template in Fast2SMS).
				$res = wp_remote_post(
					'https://www.fast2sms.com/dev/otp/send',
					$args + array(
						'headers' => array( 'authorization' => $o['key'], 'Content-Type' => 'application/json' ),
						'body'    => wp_json_encode( array( 'mobile' => $phone, 'otp_id' => $o['template'], 'otp' => $code, 'otp_length' => D4U_OTP_LEN, 'otp_expiry' => (int) ( D4U_OTP_TTL / 60 ) ) ),
					)
				);
				$ok = function ( $j ) {
					return ! ( isset( $j['return'] ) && false === $j['return'] ) && ! ( isset( $j['status'] ) && in_array( $j['status'], array( false, 'error', 'failed' ), true ) );
				};
			} else {
				// Quick SMS (route q): no DLT needed, sent from a random number, costs more per SMS.
				$res = wp_remote_post(
					'https://www.fast2sms.com/dev/bulkV2',
					$args + array(
						'headers' => array( 'authorization' => $o['key'], 'Content-Type' => 'application/json' ),
						'body'    => wp_json_encode(
							array(
								'route'   => 'q',
								'message' => $code . ' is your dawa4u login code. It works for ' . (int) ( D4U_OTP_TTL / 60 ) . ' minutes. Do not share it with anyone.',
								'numbers' => $phone,
								'flash'   => '0',
							)
						),
					)
				);
				$ok = function ( $j ) {
					return ! empty( $j['return'] );
				};
			}
			break;
		case 'msg91':
			$url = add_query_arg(
				array( 'template_id' => rawurlencode( $o['template'] ), 'mobile' => '91' . $phone, 'otp' => $code, 'otp_expiry' => (int) ( D4U_OTP_TTL / 60 ) ),
				'https://control.msg91.com/api/v5/otp'
			);
			$res = wp_remote_post(
				$url,
				$args + array(
					'headers' => array( 'authkey' => $o['key'], 'Content-Type' => 'application/json' ),
					'body'    => '{}',
				)
			);
			$ok = function ( $j ) {
				return isset( $j['type'] ) && 'success' === $j['type'];
			};
			break;
		case '2factor':
			$url = 'https://2factor.in/API/V1/' . rawurlencode( $o['key'] ) . '/SMS/' . $phone . '/' . $code . ( '' !== $o['template'] ? '/' . rawurlencode( $o['template'] ) : '' );
			$res = wp_remote_get( $url, $args );
			$ok  = function ( $j ) {
				return isset( $j['Status'] ) && 'Success' === $j['Status'];
			};
			break;
		default:
			return new WP_Error( 'd4u_sms_off', 'No SMS service is set up.' );
	}
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$body = (string) wp_remote_retrieve_body( $res );
	$json = json_decode( $body, true );
	if ( wp_remote_retrieve_response_code( $res ) >= 300 || ! is_array( $json ) || ! $ok( $json ) ) {
		return new WP_Error( 'd4u_sms_fail', 'SMS service said: ' . wp_strip_all_tags( substr( $body, 0, 300 ) ) );
	}
	return true;
}

/** Last SMS errors, for the settings page. */
function d4u_otp_log_error( $msg ) {
	$log   = (array) get_option( 'd4u_otp_errors', array() );
	$log[] = array( time(), (string) $msg );
	update_option( 'd4u_otp_errors', array_slice( $log, -5 ), false );
}

/* ------------------------------------------------------------------ codes and limits */

function d4u_otp_clean( $p ) {
	$p = preg_replace( '/\D/', '', (string) $p );
	return substr( $p, -10 );
}

/** 98765 43210 */
function d4u_otp_show( $p ) {
	return '+91 ' . substr( $p, 0, 5 ) . ' ' . substr( $p, 5 );
}

function d4u_otp_valid_phone( $p ) {
	return (bool) preg_match( '/^[6-9]\d{9}$/', $p );
}

function d4u_otp_hash( $phone, $code ) {
	return hash_hmac( 'sha256', $phone . '|' . $code, wp_salt( 'nonce' ) );
}

function d4u_otp_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore
}

/** A counter that resets after $ttl seconds. Returns the new count. */
function d4u_otp_bump( $key, $ttl ) {
	$v = get_transient( $key );
	$n = is_array( $v ) ? (int) $v[0] + 1 : 1;
	$t = is_array( $v ) ? (int) $v[1] : time() + $ttl;
	set_transient( $key, array( $n, $t ), max( 1, $t - time() ) );
	return $n;
}

function d4u_otp_count( $key ) {
	$v = get_transient( $key );
	return is_array( $v ) ? (int) $v[0] : 0;
}

/* ------------------------------------------------------------------ accounts */

/** Roles that may log in with an OTP. Everyone else (pharmacy, rider, staff) uses email + password. */
function d4u_otp_customer_ok( $user ) {
	if ( ! $user instanceof WP_User ) {
		return false;
	}
	$roles = (array) $user->roles;
	return ! array_diff( $roles, array( 'customer', 'subscriber' ) ) && ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_woocommerce' );
}

/** The account whose mobile number was confirmed with an OTP (0 if none). */
function d4u_otp_user_for( $phone ) {
	$ids = get_users(
		array(
			'meta_key'   => 'd4u_mobile', // phpcs:ignore
			'meta_value' => $phone,      // phpcs:ignore
			'fields'     => 'ID',
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'number'     => 1,
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

function d4u_otp_new_customer( $phone ) {
	$login = 'm' . $phone;
	$i     = 1;
	while ( username_exists( $login ) ) {
		$login = 'm' . $phone . '-' . ( ++$i );
	}
	$uid = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_pass'    => wp_generate_password( 32, true, true ),
			'user_email'   => '',
			'display_name' => d4u_otp_show( $phone ),
			'role'         => 'customer',
		)
	);
	if ( is_wp_error( $uid ) ) {
		return $uid;
	}
	update_user_meta( $uid, 'd4u_mobile', $phone );
	update_user_meta( $uid, 'billing_phone', $phone );
	update_user_meta( $uid, 'billing_country', 'IN' );
	update_user_meta( $uid, 'd4u_signup', 'otp' );
	do_action( 'woocommerce_created_customer', $uid, array( 'user_login' => $login ), false );
	return (int) $uid;
}

/* ------------------------------------------------------------------ REST: /wp-json/dawa4u/v1/otp/send and /otp/verify */

function d4u_otp_err( $msg, $status = 400, $extra = array() ) {
	return new WP_Error( 'd4u_otp', $msg, array_merge( array( 'status' => $status ), $extra ) );
}

/** Only our own pages may call these (stops other sites from logging people in or sending SMS). */
function d4u_otp_same_site( WP_REST_Request $req ) {
	$from = $req->get_header( 'origin' );
	if ( ! $from ) {
		$from = $req->get_header( 'referer' );
	}
	$host = $from ? wp_parse_url( $from, PHP_URL_HOST ) : '';
	return $host && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/** Shared checks. Returns '' when all is fine, or a WP_Error. */
function d4u_otp_gate( WP_REST_Request $req ) {
	if ( ! d4u_otp_on() ) {
		return d4u_otp_err( 'Log in with your mobile number is not available right now. Please use your email.', 503 );
	}
	if ( ! d4u_otp_same_site( $req ) ) {
		return d4u_otp_err( 'Please open ' . d4u_site_host() . ' and try again.', 403 );
	}
	if ( d4u_otp_web_only() && d4u_otp_from_app() ) {
		return d4u_otp_err( 'Please log in with your email in the app.', 403 );
	}
	return '';
}

add_action( 'rest_api_init', function () {
	register_rest_route(
		'dawa4u/v1',
		'/otp/send',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => 'd4u_otp_rest_send',
		)
	);
	register_rest_route(
		'dawa4u/v1',
		'/otp/verify',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => 'd4u_otp_rest_verify',
		)
	);
} );

function d4u_otp_rest_send( WP_REST_Request $req ) {
	$gate = d4u_otp_gate( $req );
	if ( $gate ) {
		return $gate;
	}
	$phone = d4u_otp_clean( $req->get_param( 'phone' ) );
	if ( ! d4u_otp_valid_phone( $phone ) ) {
		return d4u_otp_err( 'Enter your 10-digit mobile number.' );
	}
	// Linking a number to the account you're logged in to: the number must not be someone else's.
	$me = get_current_user_id();
	if ( $me ) {
		$owner = d4u_otp_user_for( $phone );
		if ( $owner && $owner !== $me ) {
			return d4u_otp_err( 'This mobile number is already used by another dawa4u account.' );
		}
	}

	$key  = 'd4u_otp_' . md5( $phone );
	$prev = get_transient( $key );
	if ( is_array( $prev ) && time() - (int) $prev['sent'] < D4U_OTP_GAP ) {
		$wait = D4U_OTP_GAP - ( time() - (int) $prev['sent'] );
		return d4u_otp_err( 'We just sent you a code. You can ask for a new one in ' . $wait . ' seconds.', 429, array( 'wait' => $wait ) );
	}
	$k_phone = 'd4u_otp_n_' . md5( $phone );
	$k_ip    = 'd4u_otp_ip_' . md5( d4u_otp_ip() );
	$k_day   = 'd4u_otp_day_' . gmdate( 'Ymd' );
	if ( d4u_otp_count( $k_phone ) >= D4U_OTP_PER_PHONE || d4u_otp_count( $k_ip ) >= D4U_OTP_PER_IP ) {
		return d4u_otp_err( 'Too many codes asked for. Please wait an hour, or log in with your email.', 429 );
	}
	if ( d4u_otp_count( $k_day ) >= max( 1, (int) d4u_otp_opt( 'daily' ) ) ) {
		d4u_otp_log_error( 'Daily limit of ' . (int) d4u_otp_opt( 'daily' ) . ' codes reached.' );
		return d4u_otp_err( 'Log in with your mobile number is busy right now. Please log in with your email.', 503 );
	}

	$code = '';
	for ( $i = 0; $i < D4U_OTP_LEN; $i++ ) {
		$code .= (string) random_int( 0, 9 );
	}
	$sent = d4u_otp_sms( $phone, $code );
	if ( is_wp_error( $sent ) ) {
		d4u_otp_log_error( $sent->get_error_message() );
		return d4u_otp_err( 'We couldn’t send the SMS just now. Please try again in a minute, or log in with your email.', 502 );
	}
	d4u_otp_bump( $k_phone, HOUR_IN_SECONDS );
	d4u_otp_bump( $k_ip, HOUR_IN_SECONDS );
	d4u_otp_bump( $k_day, DAY_IN_SECONDS );
	set_transient(
		$key,
		array(
			'hash'  => d4u_otp_hash( $phone, $code ),
			'exp'   => time() + D4U_OTP_TTL,
			'tries' => 0,
			'sent'  => time(),
			'for'   => $me, // a code asked for while logged in only links the number to that account
		),
		D4U_OTP_TTL + MINUTE_IN_SECONDS
	);
	return array(
		'ok'      => true,
		'message' => 'We sent a 6-digit code to ' . d4u_otp_show( $phone ) . '. It works for 5 minutes.',
		'wait'    => D4U_OTP_GAP,
	);
}

function d4u_otp_rest_verify( WP_REST_Request $req ) {
	$gate = d4u_otp_gate( $req );
	if ( $gate ) {
		return $gate;
	}
	$phone = d4u_otp_clean( $req->get_param( 'phone' ) );
	$code  = preg_replace( '/\D/', '', (string) $req->get_param( 'code' ) );
	if ( ! d4u_otp_valid_phone( $phone ) || strlen( $code ) !== D4U_OTP_LEN ) {
		return d4u_otp_err( 'Enter the 6-digit code from the SMS.' );
	}
	$key = 'd4u_otp_' . md5( $phone );
	$rec = get_transient( $key );
	if ( ! is_array( $rec ) || (int) $rec['exp'] < time() ) {
		delete_transient( $key );
		return d4u_otp_err( 'This code has expired. Please ask for a new one.', 410 );
	}
	$me = get_current_user_id();
	if ( (int) $rec['for'] !== $me ) {
		return d4u_otp_err( 'Please ask for a new code.', 410 );
	}
	if ( ! hash_equals( (string) $rec['hash'], d4u_otp_hash( $phone, $code ) ) ) {
		++$rec['tries'];
		if ( $rec['tries'] >= D4U_OTP_TRIES ) {
			delete_transient( $key );
			return d4u_otp_err( 'Too many wrong codes. Please ask for a new one.', 410 );
		}
		set_transient( $key, $rec, max( 60, (int) $rec['exp'] - time() + MINUTE_IN_SECONDS ) );
		$left = D4U_OTP_TRIES - $rec['tries'];
		return d4u_otp_err( 'That code is not right. ' . $left . ( 1 === $left ? ' try' : ' tries' ) . ' left.' );
	}
	delete_transient( $key ); // a code works once

	// Logged in already: save this as the account's mobile log-in.
	if ( $me ) {
		$owner = d4u_otp_user_for( $phone );
		if ( $owner && $owner !== $me ) {
			return d4u_otp_err( 'This mobile number is already used by another dawa4u account.' );
		}
		update_user_meta( $me, 'd4u_mobile', $phone );
		if ( ! get_user_meta( $me, 'billing_phone', true ) ) {
			update_user_meta( $me, 'billing_phone', $phone );
		}
		return array( 'ok' => true, 'message' => 'Done — next time you can log in with ' . d4u_otp_show( $phone ) . '.', 'reload' => true );
	}

	$uid = d4u_otp_user_for( $phone );
	$new = false;
	if ( $uid ) {
		$user = get_userdata( $uid );
		if ( ! d4u_otp_customer_ok( $user ) ) {
			return d4u_otp_err( 'This number belongs to a partner or staff account. Please log in with your email and password.', 403 );
		}
	} else {
		$uid = d4u_otp_new_customer( $phone );
		if ( is_wp_error( $uid ) ) {
			return d4u_otp_err( 'We couldn’t make your account just now. Please try again.', 500 );
		}
		$user = get_userdata( $uid );
		$new  = true;
	}

	wp_clear_auth_cookie();
	wp_set_current_user( $uid );
	wp_set_auth_cookie( $uid, true, is_ssl() );
	update_user_meta( $uid, 'd4u_last_otp_login', time() );
	do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore -- core hook, so WooCommerce moves the cart over

	$to = wp_validate_redirect( esc_url_raw( (string) $req->get_param( 'redirect' ) ), '' );
	if ( ! $to || false !== strpos( $to, 'wp-login.php' ) ) {
		$to = wc_get_page_permalink( 'myaccount' );
	}
	return array(
		'ok'       => true,
		'message'  => $new ? 'Welcome to dawa4u!' : 'You are logged in.',
		'redirect' => $to,
		'new'      => $new,
	);
}

/* ------------------------------------------------------------------ the box on the page */

/**
 * The "Log in with mobile number" box.
 *
 * @param string $redirect Where to go after logging in.
 * @param string $mode     'login' (logged out) or 'link' (logged in: add a mobile log-in to this account).
 * @param bool   $toggle   Show "Log in with email instead" (only inside a d4u_otp_wrap()).
 */
function d4u_otp_box( $redirect = '', $mode = 'login', $toggle = false ) {
	if ( ! d4u_otp_on() ) {
		return '';
	}
	wp_enqueue_script( 'dawa4u-otp', D4U_URL . 'assets/otp.js', array(), D4U_VER, true );
	$link  = 'link' === $mode;
	$attrs = ' data-send="' . esc_url( rest_url( 'dawa4u/v1/otp/send' ) ) . '" data-verify="' . esc_url( rest_url( 'dawa4u/v1/otp/verify' ) ) . '"';
	$attrs .= ' data-redirect="' . esc_url( $redirect ) . '"';
	if ( $link ) {
		$attrs .= ' data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '"'; // logged-in pages are never cached
	}
	$cls = 'd4u-otp' . ( d4u_otp_web_only() ? ' d4u-otp--web' : '' ) . ( $link ? ' d4u-otp--link' : '' );

	$out  = '<div class="' . esc_attr( $cls ) . '"' . $attrs . '>';
	$out .= '<div class="d4u-otp__body">';
	$out .= '<h3 class="d4u-otp__title">' . ( $link ? 'Log in with your mobile number next time' : 'Log in with your mobile number' ) . '</h3>';
	$out .= '<p class="d4u-small">' . ( $link ? 'We send a code to check the number. After that you can log in with it — no password needed.' : 'We send you a 6-digit code by SMS. New to dawa4u? Your account is made for you.' ) . '</p>';

	$out .= '<form class="d4u-otp__s1" novalidate>';
	$out .= '<label class="d4u-field"><span>Mobile number</span><span class="d4u-otp__tel"><span class="d4u-otp__cc" aria-hidden="true">+91</span>';
	$out .= '<input type="tel" name="d4u_mobile" inputmode="numeric" autocomplete="tel-national" maxlength="16" placeholder="98765 43210" required aria-describedby="d4u-otp-msg"></span></label>';
	$out .= '<button class="d4u-btn d4u-otp__go" type="submit">Send OTP</button>';
	$out .= '</form>';

	$out .= '<form class="d4u-otp__s2" hidden novalidate>';
	$out .= '<p class="d4u-small">Code sent to <strong class="d4u-otp__to"></strong> · <button type="button" class="d4u-otp__link d4u-otp__change">Change number</button></p>';
	$out .= '<label class="d4u-field"><span>6-digit code</span><input type="text" name="d4u_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" class="d4u-otp__code" required></label>';
	$out .= '<div class="d4u-actions"><button class="d4u-btn d4u-otp__go" type="submit">' . ( $link ? 'Confirm number' : 'Verify and log in' ) . '</button>';
	$out .= '<button type="button" class="d4u-btn d4u-btn--ghost d4u-otp__again" disabled>Send the code again</button></div>';
	$out .= '</form>';

	$out .= '<p class="d4u-otp__msg" id="d4u-otp-msg" role="status" aria-live="polite"></p>';
	$out .= '</div>';
	if ( $toggle ) {
		$out .= '<p class="d4u-small d4u-otp__switch"><button type="button" class="d4u-otp__link d4u-otp__email">Log in with email and password instead</button>';
		$out .= '<button type="button" class="d4u-otp__link d4u-otp__phone">Log in with mobile number instead</button></p>';
	}
	return $out . '</div>';
}

/** Put the OTP box above an email log-in form; the email form shows when the customer asks for it. */
function d4u_otp_wrap_open( $redirect = '' ) {
	if ( ! d4u_otp_on() ) {
		return '';
	}
	return '<div class="d4u-login is-otp' . ( d4u_otp_web_only() ? ' d4u-login--web' : '' ) . '">' . d4u_otp_box( $redirect, 'login', true ) . '<div class="d4u-login__email">';
}

function d4u_otp_wrap_close() {
	return d4u_otp_on() ? '</div></div>' : '';
}

// My account (logged out): the OTP box first, the usual email log-in / register under "instead".
add_action( 'woocommerce_before_customer_login_form', function () {
	echo d4u_otp_wrap_open( wc_get_page_permalink( 'myaccount' ) ); // phpcs:ignore -- escaped inside
}, 20 ); // after the notices (priority 10)

add_action( 'woocommerce_after_customer_login_form', function () {
	echo d4u_otp_wrap_close(); // phpcs:ignore
}, 99 );

// Checkout (guest): a quick way to log in before paying.
add_action( 'woocommerce_before_checkout_form', function () {
	if ( is_user_logged_in() || ! d4u_otp_on() ) {
		return;
	}
	echo '<details class="d4u-otp-checkout d4u-card' . ( d4u_otp_web_only() ? ' d4u-otp--web' : '' ) . '"><summary>Have an account? <strong>Log in with your mobile number</strong></summary>';
	echo d4u_otp_box( wc_get_checkout_url() ); // phpcs:ignore
	echo '</details>';
}, 5 );

// My account dashboard (logged in): add or show the mobile log-in.
add_action( 'woocommerce_account_dashboard', function () {
	$u = wp_get_current_user();
	if ( ! d4u_otp_on() || ! d4u_otp_customer_ok( $u ) ) {
		return;
	}
	$m = (string) get_user_meta( $u->ID, 'd4u_mobile', true );
	if ( $m ) {
		echo '<p class="d4u-small d4u-otp-has' . ( d4u_otp_web_only() ? ' d4u-otp--web' : '' ) . '">Mobile log-in: <strong>' . esc_html( d4u_otp_show( $m ) ) . '</strong> ✓</p>';
		return;
	}
	echo '<div class="d4u-card">' . d4u_otp_box( '', 'link' ) . '</div>'; // phpcs:ignore
} );

// Accounts made by OTP have no email yet: take the one typed at checkout.
add_action( 'woocommerce_checkout_update_customer', function ( $customer ) {
	if ( ! $customer->get_email() && $customer->get_billing_email() && ! email_exists( $customer->get_billing_email() ) ) {
		$customer->set_email( $customer->get_billing_email() );
	}
} );

/* ------------------------------------------------------------------ settings (WooCommerce → dawa4u partners) */

function d4u_otp_settings_html() {
	$o   = d4u_otp_opt();
	$out = '<h2 style="margin-top:32px" id="otp">Mobile OTP log-in</h2>';
	$out .= '<p>Customers log in on the website with their mobile number and a 6-digit SMS code. A new number gets a new customer account. Pharmacies, riders and staff keep email + password. ';
	$out .= d4u_otp_on() ? '<strong style="color:#15803d">On</strong> (' . esc_html( $o['provider'] ) . ').' : '<strong>Off</strong> — choose an SMS service below.';
	$out .= '</p>';
	$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'd4u_otp', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="d4u_otp"><table class="form-table">';

	$out .= '<tr><th>SMS service</th><td><select name="provider">';
	foreach ( array( '' => 'Off', 'fast2sms' => 'Fast2SMS (Quick SMS — no DLT set-up needed)', 'msg91' => 'MSG91 (needs your DLT-approved OTP template)', '2factor' => '2Factor.in' ) as $k => $l ) {
		$out .= '<option value="' . esc_attr( $k ) . '"' . selected( $o['provider'], $k, false ) . '>' . esc_html( $l ) . '</option>';
	}
	$out .= '</select></td></tr>';

	$fixed = defined( 'D4U_SMS_KEY' );
	$out  .= '<tr><th>API key</th><td>' . ( $fixed ? 'Set in wp-config.php (<code>D4U_SMS_KEY</code>).' : '<input name="key" type="password" class="regular-text" autocomplete="off" placeholder="' . ( $o['key'] ? 'Saved — leave empty to keep it' : '' ) . '">' );
	$out  .= '<p class="description">Fast2SMS: Dev API → API key. MSG91: Authkey. 2Factor: API key from the dashboard.</p></td></tr>';
	$out  .= '<tr><th>Template</th><td><input name="template" class="regular-text" value="' . esc_attr( $o['template'] ) . '"><p class="description">MSG91: OTP template ID (required). 2Factor: template name (optional). Fast2SMS: leave empty for Quick SMS (no DLT), or add your OTP template ID once your DLT sender and template are approved.</p></td></tr>';
	$out  .= '<tr><th>Where</th><td><label><input type="radio" name="where" value="web"' . checked( $o['where'], 'web', false ) . '> Website only</label><br><label><input type="radio" name="where" value="all"' . checked( $o['where'], 'all', false ) . '> Website and the dawa4u phone apps</label></td></tr>';
	$out  .= '<tr><th>Most codes a day</th><td><input name="daily" type="number" min="10" max="100000" class="small-text" value="' . esc_attr( (int) $o['daily'] ) . '"> <span class="description">All numbers together. Stops anyone from running up your SMS bill.</span></td></tr>';
	$out  .= '<tr><th>Send a test code</th><td><input name="test" type="tel" class="regular-text" placeholder="Your 10-digit mobile number"> <span class="description">Optional. Sends one SMS after saving.</span></td></tr>';
	$out  .= '</table>' . get_submit_button( 'Save mobile log-in', 'secondary' ) . '</form>';

	$sent = d4u_otp_count( 'd4u_otp_day_' . gmdate( 'Ymd' ) );
	$out .= '<p class="description">Codes sent today: ' . (int) $sent . '.</p>';
	$errs = (array) get_option( 'd4u_otp_errors', array() );
	if ( $errs ) {
		$out .= '<p><strong>Last SMS problems:</strong></p><ul>';
		foreach ( array_reverse( $errs ) as $e ) {
			$out .= '<li><code>' . esc_html( wp_date( 'j M H:i', (int) $e[0] ) ) . '</code> ' . esc_html( $e[1] ) . '</li>';
		}
		$out .= '</ul>';
	}
	return $out;
}

add_action( 'admin_post_d4u_otp', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'd4u_otp' ) ) {
		wp_die( 'Not allowed.' );
	}
	$p   = wp_unslash( $_POST ); // phpcs:ignore
	$old = (array) get_option( 'd4u_otp', array() );
	$new = array(
		'provider' => in_array( isset( $p['provider'] ) ? $p['provider'] : '', array( '', 'fast2sms', 'msg91', '2factor' ), true ) ? $p['provider'] : '',
		'key'      => isset( $p['key'] ) && '' !== trim( $p['key'] ) ? sanitize_text_field( trim( $p['key'] ) ) : ( isset( $old['key'] ) ? $old['key'] : '' ),
		'template' => sanitize_text_field( isset( $p['template'] ) ? trim( $p['template'] ) : '' ),
		'where'    => isset( $p['where'] ) && 'all' === $p['where'] ? 'all' : 'web',
		'daily'    => max( 10, min( 100000, absint( isset( $p['daily'] ) ? $p['daily'] : 300 ) ) ),
	);
	update_option( 'd4u_otp', $new, false );
	$msg  = 'Saved.';
	$test = d4u_otp_clean( isset( $p['test'] ) ? $p['test'] : '' );
	if ( $test ) {
		if ( ! d4u_otp_valid_phone( $test ) ) {
			$msg = 'Saved. The test number is not a 10-digit mobile number.';
		} elseif ( ! d4u_otp_on() ) {
			$msg = 'Saved. Choose an SMS service and add the key to send a test.';
		} else {
			$r   = d4u_otp_sms( $test, (string) random_int( 100000, 999999 ) );
			$msg = is_wp_error( $r ) ? 'Saved, but the test SMS failed: ' . $r->get_error_message() : 'Saved. Test code sent to ' . d4u_otp_show( $test ) . '.';
			if ( is_wp_error( $r ) ) {
				d4u_otp_log_error( $r->get_error_message() );
			}
		}
	}
	set_transient( 'd4u_otp_notice', $msg, 120 );
	wp_safe_redirect( admin_url( 'admin.php?page=d4u-partners#otp' ) );
	exit;
} );

add_action( 'admin_notices', function () {
	$msg = get_transient( 'd4u_otp_notice' );
	if ( $msg && isset( $_GET['page'] ) && 'd4u-partners' === $_GET['page'] ) { // phpcs:ignore
		delete_transient( 'd4u_otp_notice' );
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}
} );
