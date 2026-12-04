<?php
/**
 * Two addresses, one dawa4u: the customer shop on the main address (dawa4u.com) and the
 * pharmacy app on its own address (dawa4u.in). Both are this same WordPress, so an order
 * placed on the shop is in the pharmacy app at once — same orders, stock, prescriptions.
 *
 * On the pharmacy address only the pharmacy app (and what it needs to log in and work) is
 * served; every other page goes to the same page on the shop. On the shop, the pharmacy
 * app goes to the pharmacy address. Off until an address is saved and it answers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The pharmacy app's own address (host only, no www), or '' when off. */
function d4u_ph_host() {
	$h = defined( 'D4U_PH_HOST' ) ? (string) D4U_PH_HOST : (string) get_option( 'd4u_ph_host', '' );
	return strtolower( preg_replace( '/^www\./', '', trim( $h ) ) );
}

/** The shop's address, as saved in WordPress (before this file changes it for pharmacy requests). */
function d4u_main_home() {
	static $home = null;
	if ( null === $home ) {
		remove_filter( 'option_home', 'd4u_ph_home_filter' );
		$home = untrailingslashit( (string) get_option( 'home' ) );
		if ( d4u_on_ph_host() ) {
			add_filter( 'option_home', 'd4u_ph_home_filter' );
		}
	}
	return $home;
}

function d4u_req_host() {
	$h = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ) : ''; // phpcs:ignore
	return preg_replace( array( '/:\d+$/', '/^www\./' ), '', $h );
}

/** Is this request on the pharmacy address? */
function d4u_on_ph_host() {
	static $on = null;
	if ( null === $on ) {
		$ph   = d4u_ph_host();
		$main = preg_replace( '/^www\./', '', (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
		$on   = '' !== $ph && $ph !== $main && d4u_req_host() === $ph;
	}
	return $on;
}

function d4u_ph_home_filter() {
	return 'https://' . d4u_ph_host();
}

if ( d4u_on_ph_host() ) {
	// Links, forms, log-in cookies and REST calls all stay on the pharmacy address.
	add_filter( 'option_home', 'd4u_ph_home_filter' );
	add_filter( 'option_siteurl', 'd4u_ph_home_filter' );
	add_filter( 'redirect_canonical', '__return_false' );
}

/** Paths the pharmacy address serves itself. Everything else goes to the shop. */
function d4u_ph_path_ok( $path ) {
	return (bool) preg_match( '#^/(pharmacy-dashboard(/|$)|wp-login\.php|wp-admin/(admin-ajax|admin-post)\.php|wp-json/|wp-cron\.php|my-account/lost-password|my-account/customer-logout|robots\.txt|favicon\.ico)#', $path );
}

add_action( 'plugins_loaded', function () {
	if ( '' === d4u_ph_host() || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
		return;
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	if ( d4u_on_ph_host() ) {
		if ( '/' === $path || '' === $path ) {
			wp_redirect( 'https://' . d4u_ph_host() . '/pharmacy-dashboard/' . ( strpos( $uri, '?' ) !== false ? substr( $uri, strpos( $uri, '?' ) ) : '' ), 302 ); // phpcs:ignore
			exit;
		}
		if ( ! d4u_ph_path_ok( $path ) ) {
			wp_redirect( d4u_main_home() . $uri, 301 ); // phpcs:ignore -- the same page on the shop
			exit;
		}
		return;
	}
	// On the shop: the pharmacy app lives on its own address.
	if ( preg_match( '#^/pharmacy-dashboard(/|$)#', $path ) && d4u_req_host() === preg_replace( '/^www\./', '', (string) wp_parse_url( d4u_main_home(), PHP_URL_HOST ) ) ) {
		wp_redirect( 'https://' . d4u_ph_host() . $uri, 302 ); // phpcs:ignore
		exit;
	}
}, 1 );

/** Admin: where the pharmacy app lives. */
function d4u_hosts_settings_html() {
	$h   = d4u_ph_host();
	$out = '<h2 style="margin-top:32px">Pharmacy app address</h2>';
	$out .= '<p>Customers shop on <code>' . esc_html( preg_replace( '#^https?://#', '', d4u_main_home() ) ) . '</code>. Give pharmacies their own address (for example <code>dawa4u.in</code>) — it shows only the pharmacy app, and other pages there open the shop. Both are this same site, so orders, stock and prescriptions are shared. The address must already point to this website (Hostinger → add it as a parked/alias domain, with SSL).</p>';
	if ( defined( 'D4U_PH_HOST' ) ) {
		return $out . '<p>Set in the server configuration: <code>' . esc_html( $h ) . '</code>.</p>';
	}
	$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'd4u_hosts', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="d4u_hosts">';
	$out .= '<p><label>Pharmacy app address <input name="ph_host" class="regular-text" placeholder="dawa4u.in" value="' . esc_attr( $h ) . '"></label> <span class="description">Leave empty to keep the pharmacy app on this address.</span></p>';
	$out .= get_submit_button( 'Save address', 'secondary' ) . '</form>';
	$err = get_transient( 'd4u_hosts_err' );
	if ( $err ) {
		delete_transient( 'd4u_hosts_err' );
		$out .= '<p style="color:#b42318"><strong>' . esc_html( $err ) . '</strong></p>';
	} elseif ( $h ) {
		$out .= '<p>Pharmacy app: <a href="' . esc_url( 'https://' . $h . '/pharmacy-dashboard/' ) . '">https://' . esc_html( $h ) . '/pharmacy-dashboard/</a></p>';
	}
	return $out;
}

add_action( 'admin_post_d4u_hosts', function () {
	if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'd4u_hosts' ) ) {
		wp_die( 'Not allowed.' );
	}
	$h = strtolower( trim( sanitize_text_field( wp_unslash( (string) ( $_POST['ph_host'] ?? '' ) ) ) ) ); // phpcs:ignore
	$h = preg_replace( array( '#^https?://#', '#/.*$#', '/^www\./' ), '', $h );
	if ( '' !== $h ) {
		$main = preg_replace( '/^www\./', '', (string) wp_parse_url( d4u_main_home(), PHP_URL_HOST ) );
		$ok   = preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $h ) && $h !== $main;
		// It must reach this very site: ask it for a one-time word we just stored.
		if ( $ok ) {
			$word = wp_generate_password( 20, false, false );
			set_transient( 'd4u_hosts_ping', $word, 5 * MINUTE_IN_SECONDS );
			$r  = wp_remote_get( 'https://' . $h . '/wp-json/dawa4u/v1/host-ping', array( 'timeout' => 15, 'redirection' => 0 ) );
			$ok = ! is_wp_error( $r ) && trim( wp_remote_retrieve_body( $r ), "\" \n" ) === $word;
			delete_transient( 'd4u_hosts_ping' );
		}
		if ( ! $ok ) {
			set_transient( 'd4u_hosts_err', 'https://' . $h . ' does not open this website yet (add it as a parked/alias domain with SSL in Hostinger, then save again). Nothing was changed.', 300 );
			wp_safe_redirect( admin_url( 'admin.php?page=d4u-partners' ) );
			exit;
		}
	}
	update_option( 'd4u_ph_host', $h, true );
	wp_safe_redirect( admin_url( 'admin.php?page=d4u-partners&done=1' ) );
	exit;
} );

add_action( 'rest_api_init', function () {
	register_rest_route( 'dawa4u/v1', '/host-ping', array(
		'methods'             => 'GET',
		'permission_callback' => '__return_true',
		'callback'            => function () {
			return (string) get_transient( 'd4u_hosts_ping' );
		},
	) );
} );
