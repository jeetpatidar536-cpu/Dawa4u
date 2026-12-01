<?php
/**
 * Prescription price quotes.
 *
 * A customer sends only a prescription. It goes to the pharmacies near them (up to 5). Each pharmacy reads it
 * and sends its price — never more than MRP — or says it can't fill it. The customer sees every price, best
 * price on top, chooses one and pays; that pharmacy packs and ships. "None of these" at the bottom cancels.
 *
 * Normal (catalogue) orders don't use this: they already have the best price.
 *
 * Order meta:
 *   _d4u_quote_mode = yes
 *   _d4u_quote_ph   one row per pharmacy still in the running (for queries); removed once it is out
 *   _d4u_quotes     [ pharmacy id => [ state asked|sent|declined|chosen|lost, lines [[pid, qty, price]], items, total, note, reason, at ] ]
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** How many nearby pharmacies get each prescription. */
function d4u_quote_max() {
	return max( 1, (int) apply_filters( 'd4u_quote_max', 5 ) );
}

function d4u_is_quote( $order ) {
	return $order instanceof WC_Order && 'yes' === $order->get_meta( '_d4u_quote_mode' );
}

function d4u_quotes( $order ) {
	$q = $order->get_meta( '_d4u_quotes' );
	return is_array( $q ) ? $q : array();
}

function d4u_quote_save( $order, $quotes ) {
	$order->update_meta_data( '_d4u_quotes', $quotes );
	$order->save();
}

/** Take a pharmacy out of the running (it no longer sees the request). */
function d4u_quote_drop( $order, $uid ) {
	foreach ( $order->get_meta( '_d4u_quote_ph', false ) as $m ) {
		if ( (string) $m->value === (string) (int) $uid ) {
			$order->delete_meta_data_by_mid( $m->id );
		}
	}
}

/** Delivery, handling and dawaPass for a medicine amount — the same as the order will get. */
function d4u_quote_charges( $customer, $items ) {
	$pass = d4u_has_pass( $customer );
	$ship = $pass ? 0 : (float) d4u_opt( 'delivery_fee' );
	$hand = (float) d4u_opt( 'handling_fee' );
	$off  = $pass && $items > 0 ? round( $items * (float) d4u_opt( 'pass_off' ) / 100 ) : 0;
	return array(
		'ship'  => $ship,
		'hand'  => $hand,
		'off'   => $off,
		'pass'  => $pass,
		'total' => max( 0, $items + $ship + $hand - $off ),
	);
}

/* ------------------------------------------------------------------ 1. send the prescription to nearby pharmacies */

function d4u_quote_prepare( $order ) {
	if ( ! $order->get_meta( '_d4u_code' ) ) {
		$order->update_meta_data( '_d4u_code', d4u_new_code() );
	}
	$pin    = d4u_order_pin( $order );
	$list   = d4u_rank_pharmacies( $pin );
	$open   = array_filter( $list, function ( $r ) {
		return $r['open'];
	} );
	$pick   = array_slice( $open ? array_values( $open ) : $list, 0, d4u_quote_max() );
	$quotes = array();
	foreach ( $pick as $r ) {
		$quotes[ (int) $r['id'] ] = array( 'state' => 'asked', 'at' => time() );
		$order->add_meta_data( '_d4u_quote_ph', (string) (int) $r['id'] );
	}
	$order->update_meta_data( '_d4u_quote_mode', 'yes' );
	$order->update_meta_data( '_d4u_quotes', $quotes );
	$order->add_order_note(
		$quotes
			? sprintf( 'Prescription sent to %d pharmac%s near PIN %s for prices: %s.', count( $quotes ), 1 === count( $quotes ) ? 'y' : 'ies', $pin, implode( ', ', array_map( 'd4u_partner_name', array_keys( $quotes ) ) ) )
			: 'No partner pharmacy covers PIN ' . $pin . ' yet — the dawa4u team needs to find one.'
	);
	return array_keys( $quotes );
}

/** Email the pharmacies asked for a price. */
function d4u_quote_mail_pharmacies( $order ) {
	foreach ( d4u_quotes( $order ) as $uid => $q ) {
		if ( 'asked' !== $q['state'] ) {
			continue;
		}
		d4u_mail(
			d4u_user_email( $uid ),
			'Prescription near you — send your price (#' . $order->get_order_number() . ')',
			'A customer wants your price',
			'<p>A customer at PIN ' . esc_html( d4u_order_pin( $order ) ) . ' sent a prescription to the pharmacies near them. Read it, add the medicines and your price. The customer picks the price they like — the best price is shown first.</p><p><a href="' . esc_url( function_exists( 'd4u_ph_url' ) ? d4u_ph_url( 'requests' ) : d4u_page_url( 'pharmacy' ) ) . '">Send your price</a></p>'
		);
	}
}

/* ------------------------------------------------------------------ 2. a pharmacy sends its price (or can't) */

/** The order this pharmacy may price. */
/** One reply at a time per prescription, so two pharmacies answering together don't overwrite each other. */
function d4u_quote_lock() {
	$id = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0; // phpcs:ignore
	if ( $id && function_exists( 'd4u_lock' ) && d4u_lock( 'quote_' . $id ) ) {
		register_shutdown_function( 'd4u_unlock', 'quote_' . $id );
	}
	return $id;
}

function d4u_quote_acting_order() {
	$uid   = get_current_user_id();
	$order = wc_get_order( d4u_quote_lock() );
	if ( ! $order || ! d4u_is_quote( $order ) ) {
		d4u_back( 'Order not found.', 'error' );
	}
	if ( ! d4u_is_pharmacy( $uid ) || 'approved' !== d4u_status( $uid ) ) {
		d4u_back( 'Your account is not approved yet.', 'error' );
	}
	$quotes = d4u_quotes( $order );
	if ( ! isset( $quotes[ $uid ] ) || ! in_array( $quotes[ $uid ]['state'], array( 'asked', 'sent' ), true ) ) {
		d4u_back( 'This prescription is not open for your price any more.', 'error' );
	}
	if ( ! $order->has_status( 'd4u-request' ) ) {
		d4u_back( 'The customer already chose (order #' . $order->get_order_number() . ').', 'error' );
	}
	return array( $order, $quotes, $uid );
}

function d4u_do_ph_quote() {
	list( $order, $quotes, $uid ) = d4u_quote_acting_order();
	$who = d4u_partner_name( $uid );

	if ( 'decline' === ( isset( $_POST['decision'] ) ? sanitize_key( $_POST['decision'] ) : '' ) ) { // phpcs:ignore
		$reason            = sanitize_text_field( isset( $_POST['reason'] ) ? wp_unslash( $_POST['reason'] ) : '' ); // phpcs:ignore
		$quotes[ $uid ]    = array_merge( $quotes[ $uid ], array( 'state' => 'declined', 'reason' => substr( $reason, 0, 200 ), 'at' => time() ) );
		d4u_quote_drop( $order, $uid );
		$order->add_order_note( $who . ' can’t fill this prescription' . ( '' !== $reason ? ' (' . $reason . ')' : '' ) . '.' );
		d4u_quote_save( $order, $quotes );
		d4u_quote_after_reply( $order );
		d4u_back( 'Thanks — the customer will choose from the other pharmacies.', 'ok' );
	}

	$pids   = isset( $_POST['pid'] ) ? array_map( 'absint', (array) $_POST['pid'] ) : array(); // phpcs:ignore
	$qtys   = isset( $_POST['qty'] ) ? array_map( 'absint', (array) $_POST['qty'] ) : array(); // phpcs:ignore
	$prices = isset( $_POST['price'] ) ? (array) wp_unslash( $_POST['price'] ) : array(); // phpcs:ignore
	$lines  = array();
	$errors = array();
	foreach ( $pids as $i => $pid ) {
		if ( ! $pid || d4u_is_pass_product( $pid ) ) {
			continue;
		}
		$p = wc_get_product( $pid );
		if ( ! $p || ! $p->is_purchasable() ) {
			continue;
		}
		$mrp   = (float) $p->get_price();
		$raw   = isset( $prices[ $i ] ) ? trim( str_replace( array( '₹', ',' ), '', (string) $prices[ $i ] ) ) : '';
		$price = '' === $raw ? $mrp : round( (float) $raw, 2 );
		if ( $price <= 0 ) {
			$errors[] = $p->get_name() . ': enter a price.';
			continue;
		}
		if ( $price > $mrp ) {
			$errors[] = $p->get_name() . ': your price can’t be more than MRP (' . wp_strip_all_tags( wc_price( $mrp ) ) . ').';
			continue;
		}
		$q       = isset( $qtys[ $i ] ) ? min( 20, max( 1, $qtys[ $i ] ) ) : 1;
		$lines[] = array( $pid, $q, $price );
	}
	if ( $errors ) {
		d4u_fail( $errors );
	}
	if ( ! $lines ) {
		d4u_fail( array( 'Choose at least one medicine.' ) );
	}
	$items = 0;
	foreach ( $lines as $l ) {
		$items += $l[1] * $l[2];
	}
	$first          = 'asked' === $quotes[ $uid ]['state'];
	$c              = d4u_quote_charges( $order->get_customer_id(), $items );
	$quotes[ $uid ] = array(
		'state' => 'sent',
		'lines' => $lines,
		'items' => round( $items, 2 ),
		'total' => round( $c['total'], 2 ),
		'note'  => substr( sanitize_text_field( isset( $_POST['note'] ) ? wp_unslash( $_POST['note'] ) : '' ), 0, 200 ), // phpcs:ignore
		'at'    => time(),
	);
	$order->add_order_note( sprintf( '%s %s a price: %s.', $who, $first ? 'sent' : 'changed', wp_strip_all_tags( wc_price( $c['total'] ) ) ) );
	d4u_quote_save( $order, $quotes );
	d4u_quote_after_reply( $order, $first ? $uid : 0 );
	d4u_back( 'Price sent: ' . wp_strip_all_tags( wc_price( $c['total'] ) ) . ' with delivery. The customer sees every price, best first — you hear from us if they choose you.', 'ok' );
}

/** After a pharmacy replied: tell the customer, or close the request if nobody can fill it. */
function d4u_quote_after_reply( $order, $new_from = 0 ) {
	$quotes = d4u_quotes( $order );
	$sent   = array_filter( $quotes, function ( $q ) {
		return 'sent' === $q['state'];
	} );
	$asked  = array_filter( $quotes, function ( $q ) {
		return 'asked' === $q['state'];
	} );
	if ( ! $sent && ! $asked ) { // everybody said no
		$order->update_meta_data( '_d4u_rx_state', 'rejected' );
		$order->update_meta_data( '_d4u_rx_reason', 'none of the pharmacies near you can fill this prescription right now' );
		$order->save();
		$order->update_status( 'cancelled', 'No nearby pharmacy could fill the prescription.' );
		d4u_mail( get_option( 'admin_email' ), 'Prescription #' . $order->get_order_number() . ' — no pharmacy could fill it', 'No pharmacy could fill it', '<p>Every pharmacy asked said no. The customer was told.</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">Open the order</a></p>' );
		return;
	}
	if ( ! $sent ) {
		return;
	}
	$best = min( wp_list_pluck( $sent, 'total' ) );
	if ( $new_from && 1 === count( $sent ) ) {
		d4u_mail_customer( $order, 'You have a price for your prescription', 'A pharmacy sent its price',
			'<p>' . esc_html( d4u_partner_name( $new_from ) ) . ' can send your medicines for <strong>' . wp_kses_post( wc_price( $best ) ) . '</strong> with delivery.' . ( $asked ? ' ' . count( $asked ) . ' more pharmac' . ( 1 === count( $asked ) ? 'y is' : 'ies are' ) . ' still checking — you can wait for more prices or choose now.' : '' ) . '</p>' );
	} elseif ( ! $asked && ! $order->get_meta( '_d4u_quote_all_mailed' ) ) { // the last pharmacy just answered
		$order->update_meta_data( '_d4u_quote_all_mailed', 1 );
		$order->save();
		d4u_mail_customer( $order, 'All prices are in — best ' . wp_strip_all_tags( wc_price( $best ) ), 'All prices are in',
			'<p>' . count( $sent ) . ' pharmacies sent a price. The best is <strong>' . wp_kses_post( wc_price( $best ) ) . '</strong> with delivery. Choose the one you like.</p>' );
	}
}

/* ------------------------------------------------------------------ 3. the customer chooses (or says none) */

function d4u_quote_customer_order() {
	$order = wc_get_order( d4u_quote_lock() );
	if ( ! $order || ! d4u_is_quote( $order ) || (int) $order->get_customer_id() !== get_current_user_id() || ! get_current_user_id() ) {
		d4u_back( 'Order not found.', 'error' );
	}
	if ( ! $order->has_status( 'd4u-request' ) ) {
		d4u_back( 'You already decided on this prescription.', 'error', $order->get_view_order_url() );
	}
	return $order;
}

function d4u_do_rx_choose() {
	$order  = d4u_quote_customer_order();
	$ph     = isset( $_POST['ph'] ) ? absint( $_POST['ph'] ) : 0; // phpcs:ignore
	$quotes = d4u_quotes( $order );
	if ( ! isset( $quotes[ $ph ] ) || 'sent' !== $quotes[ $ph ]['state'] ) {
		d4u_back( 'That price is no longer available. Please choose another.', 'error', $order->get_view_order_url() );
	}
	foreach ( $order->get_items() as $id => $item ) {
		$order->remove_item( $id );
	}
	foreach ( $quotes[ $ph ]['lines'] as $l ) {
		$p = wc_get_product( (int) $l[0] );
		if ( ! $p ) {
			continue;
		}
		$line = (float) $l[1] * (float) $l[2];
		$order->add_product( $p, (int) $l[1], array( 'subtotal' => $line, 'total' => $line ) );
	}
	d4u_order_add_charges( $order );
	foreach ( $quotes as $uid => $q ) {
		if ( (int) $uid === $ph ) {
			$quotes[ $uid ]['state'] = 'chosen';
		} elseif ( in_array( $q['state'], array( 'asked', 'sent' ), true ) ) {
			$quotes[ $uid ]['state'] = 'lost';
		}
		d4u_quote_drop( $order, $uid );
	}
	$order->update_meta_data( '_d4u_quotes', $quotes );
	$order->update_meta_data( '_d4u_pharmacy', $ph );
	$order->update_meta_data( '_d4u_rx_state', 'approved' );
	$order->update_meta_data( '_d4u_rx_by', $ph );
	$order->save();
	if ( function_exists( 'd4u_reserve_stock' ) && function_exists( 'd4u_lock' ) && d4u_lock( 'route' ) ) {
		d4u_reserve_stock( $order, $ph );
		d4u_unlock( 'route' );
	}
	if ( function_exists( 'd4u_svc_on' ) && d4u_svc_on() ) { // Redis hold on the VPS, same as catalogue orders
		d4u_svc_hold( $order, array( array( 'id' => $ph ) ), d4u_order_need( $order ) );
	}
	$order->update_status( 'pending', 'Customer chose ' . d4u_partner_name( $ph ) . ' at ' . wp_strip_all_tags( wc_price( $order->get_total() ) ) . '. Waiting for payment.' );

	d4u_mail( d4u_user_email( $ph ), 'The customer chose your price — #' . $order->get_order_number(), 'You got the order',
		'<p>The customer chose your price for prescription #' . esc_html( $order->get_order_number() ) . ' (' . wp_kses_post( wc_price( $order->get_total() ) ) . '). It comes to “To pack” as soon as they pay.</p><p><a href="' . esc_url( d4u_page_url( 'pharmacy' ) ) . '">Open the pharmacy dashboard</a></p>' );
	foreach ( $quotes as $uid => $q ) {
		if ( 'lost' === $q['state'] && ! empty( $q['lines'] ) ) {
			d4u_mail( d4u_user_email( $uid ), 'Prescription #' . $order->get_order_number() . ' — customer chose another pharmacy', 'Not this time',
				'<p>Thanks for sending your price. The customer chose another pharmacy this time.</p>' );
		}
	}
	d4u_back( 'Done — ' . d4u_partner_name( $ph ) . ' will send your medicines. Pay ' . wp_strip_all_tags( wc_price( $order->get_total() ) ) . ' to get them on the way.', 'ok', $order->get_checkout_payment_url() );
}

function d4u_do_rx_decline() {
	$order  = d4u_quote_customer_order();
	$quotes = d4u_quotes( $order );
	foreach ( $quotes as $uid => $q ) {
		if ( in_array( $q['state'], array( 'asked', 'sent' ), true ) ) {
			$quotes[ $uid ]['state'] = 'lost';
		}
		d4u_quote_drop( $order, $uid );
	}
	$order->update_meta_data( '_d4u_quotes', $quotes );
	$order->update_meta_data( '_d4u_rx_state', 'declined' );
	$order->save();
	$order->update_status( 'cancelled', 'The customer didn’t choose any of the prices.' );
	d4u_back( 'Okay — your request is cancelled and nothing is charged. You can send the prescription again any time.', 'ok', $order->get_view_order_url() );
}

/* ------------------------------------------------------------------ what the customer sees */

function d4u_quote_customer_html( $order ) {
	$quotes = d4u_quotes( $order );
	$sent   = array_filter( $quotes, function ( $q ) {
		return 'sent' === $q['state'];
	} );
	$asked  = count( array_filter( $quotes, function ( $q ) {
		return 'asked' === $q['state'];
	} ) );
	uasort( $sent, function ( $a, $b ) {
		return $a['total'] <=> $b['total'] ?: $a['at'] <=> $b['at'];
	} );
	$out = '<section class="d4u-quotes">';
	if ( ! $quotes ) {
		return $out . '<p class="d4u-track__msg">We are finding a pharmacy near you. You’ll get an email as soon as there is a price.</p></section>';
	}
	if ( ! $sent ) {
		return $out . '<p class="d4u-track__msg">Your prescription went to ' . count( $quotes ) . ' pharmac' . ( 1 === count( $quotes ) ? 'y' : 'ies' ) . ' near you. Each one reads it and sends its price — you’ll get an email with the first price, and you choose the one you like.</p></section>';
	}
	$out .= '<h3 class="d4u-quotes__h">Choose your price</h3>';
	$out .= '<p class="d4u-small">' . count( $sent ) . ' of ' . count( $quotes ) . ' pharmacies sent a price' . ( $asked ? ' · ' . $asked . ' still checking — this page updates by itself' : '' ) . '. Best price first. You pay only after you choose.</p>';
	$i    = 0;
	foreach ( $sent as $uid => $q ) {
		$c      = d4u_quote_charges( $order->get_customer_id(), $q['items'] );
		$mrp    = 0;
		$rows   = '';
		foreach ( $q['lines'] as $l ) {
			$p     = wc_get_product( (int) $l[0] );
			$m     = $p ? (float) $p->get_price() : (float) $l[2];
			$mrp  += $m * $l[1];
			$rows .= '<li><span>' . esc_html( ( $p ? $p->get_name() : 'Medicine' ) . ' × ' . (int) $l[1] ) . '</span><span>' . ( $l[2] < $m ? '<s>' . wp_kses_post( wc_price( $m * $l[1] ) ) . '</s> ' : '' ) . wp_kses_post( wc_price( $l[2] * $l[1] ) ) . '</span></li>';
		}
		$save   = max( 0, $mrp - $q['items'] );
		$city   = get_user_meta( $uid, 'd4u_city', true );
		$out   .= '<article class="d4u-quote' . ( 0 === $i ? ' is-best' : '' ) . '">';
		$out   .= '<header><div><strong>' . esc_html( d4u_partner_name( $uid ) ) . '</strong>' . ( $city ? '<span class="d4u-small"> · ' . esc_html( $city ) . '</span>' : '' ) . '</div>' . ( 0 === $i ? '<span class="d4u-quote__best">Best price</span>' : '' ) . '</header>';
		$out   .= '<ul class="d4u-quote__lines">' . $rows;
		$out   .= '<li class="d4u-small"><span>' . ( $c['pass'] ? 'Delivery (free with dawaPass)' : 'Delivery' ) . '</span><span>' . wp_kses_post( wc_price( $c['ship'] ) ) . '</span></li>';
		if ( $c['hand'] > 0 ) {
			$out .= '<li class="d4u-small"><span>Handling</span><span>' . wp_kses_post( wc_price( $c['hand'] ) ) . '</span></li>';
		}
		if ( $c['off'] > 0 ) {
			$out .= '<li class="d4u-small"><span>dawaPass savings</span><span>−' . wp_kses_post( wc_price( $c['off'] ) ) . '</span></li>';
		}
		$out .= '<li class="d4u-quote__total"><span>Total</span><span>' . wp_kses_post( wc_price( $c['total'] ) ) . '</span></li></ul>';
		if ( $save > 0 ) {
			$out .= '<p class="d4u-quote__save">' . esc_html( 'You save ' . wp_strip_all_tags( wc_price( $save ) ) . ' on MRP' ) . '</p>';
		}
		if ( ! empty( $q['note'] ) ) {
			$out .= '<p class="d4u-note">“' . esc_html( $q['note'] ) . '”</p>';
		}
		$out .= d4u_form_open( 'rx_choose', 'd4u-inline' ) . '<input type="hidden" name="order" value="' . (int) $order->get_id() . '"><input type="hidden" name="ph" value="' . (int) $uid . '">';
		$out .= '<button class="button d4u-btn' . ( 0 === $i ? ' d4u-btn-gold' : '' ) . '" type="submit">Choose · ' . wp_kses_post( wc_price( $c['total'] ) ) . '</button></form>';
		$out .= '</article>';
		$i++;
	}
	$out .= '<div class="d4u-quotes__none">' . d4u_form_open( 'rx_decline', 'd4u-inline' ) . '<input type="hidden" name="order" value="' . (int) $order->get_id() . '"><p class="d4u-small">Don’t like these prices?</p><button class="button d4u-btn--ghost" type="submit">None of these — cancel my request</button></form></div>';
	return $out . '</section>';
}

/* ------------------------------------------------------------------ what the pharmacy sees */

/** This pharmacy's quote request card. */
function d4u_quote_card( $o ) {
	$uid    = get_current_user_id();
	$boss   = d4u_is_boss( $uid );
	$quotes = d4u_quotes( $o );
	$mine   = isset( $quotes[ $uid ] ) ? $quotes[ $uid ] : null;
	$out    = '<article class="d4u-card d4u-order d4u-qcard">';
	$out   .= '<header><strong>#' . esc_html( $o->get_order_number() ) . '</strong><span class="d4u-small">' . esc_html( d4u_ago( $o ) ) . ' · PIN ' . esc_html( d4u_order_pin( $o ) ) . '</span></header>';
	$out   .= '<p class="d4u-small">' . count( $quotes ) . ' pharmacies near the customer were asked. The customer sees every price, <strong>best price first</strong>, and chooses one.</p>';
	if ( $o->get_customer_note() ) {
		$out .= '<p class="d4u-note">“' . esc_html( $o->get_customer_note() ) . '”</p>';
	}
	$out .= d4u_files_html( $o );

	if ( $boss ) {
		$out .= '<ul class="d4u-small">';
		foreach ( $quotes as $ph => $q ) {
			$out .= '<li>' . esc_html( d4u_partner_name( $ph ) ) . ': ' . esc_html( array( 'asked' => 'checking', 'sent' => 'sent ' . wp_strip_all_tags( wc_price( isset( $q['total'] ) ? $q['total'] : 0 ) ), 'declined' => 'can’t fill it', 'chosen' => 'chosen', 'lost' => 'not chosen' )[ $q['state'] ] ) . '</li>';
		}
		return $out . '</ul></article>';
	}
	if ( $mine && 'sent' === $mine['state'] ) {
		$out .= '<p class="d4u-quote__mine">Your price: <strong>' . wp_kses_post( wc_price( $mine['total'] ) ) . '</strong> with delivery — waiting for the customer.</p>';
		$out .= '<details class="d4u-reject"><summary>Change my price</summary>' . d4u_quote_form( $o, $mine ) . '</details>';
		return $out . '</article>';
	}
	$out .= d4u_quote_form( $o, null );
	$out .= '<details class="d4u-reject"><summary>Can’t fill it</summary>' . d4u_form_open( 'ph_quote' ) . '<input type="hidden" name="order" value="' . esc_attr( $o->get_id() ) . '"><input type="hidden" name="decision" value="decline"><label class="d4u-field"><span>Reason (optional)</span><input name="reason" placeholder="e.g. don’t have these medicines"></label><button class="d4u-btn d4u-btn--danger" type="submit">I can’t fill it</button></form></details>';
	return $out . '</article>';
}

function d4u_quote_form( $o, $mine ) {
	$lines = $mine && ! empty( $mine['lines'] ) ? $mine['lines'] : array();
	$out   = d4u_form_open( 'ph_quote', 'd4u-fill d4u-qform' ) . '<input type="hidden" name="order" value="' . esc_attr( $o->get_id() ) . '">';
	$out  .= '<div class="d4u-qrow d4u-qrow--head d4u-small"><span>Medicine</span><span>Qty</span><span>Your price each (₹)</span></div>';
	for ( $i = 0; $i < max( 6, count( $lines ) + 1 ); $i++ ) {
		$l    = isset( $lines[ $i ] ) ? $lines[ $i ] : null;
		$opts = d4u_product_options();
		if ( $l ) {
			$opts = str_replace( 'value="' . (int) $l[0] . '"', 'value="' . (int) $l[0] . '" selected', $opts );
		}
		$out .= '<div class="d4u-qrow"><select name="pid[]" aria-label="Medicine">' . $opts . '</select>';
		$out .= '<input type="number" name="qty[]" min="1" max="20" value="' . ( $l ? (int) $l[1] : 1 ) . '" aria-label="Quantity">';
		$out .= '<input type="text" name="price[]" inputmode="decimal" placeholder="MRP" value="' . ( $l ? esc_attr( $l[2] ) : '' ) . '" aria-label="Your price for one"></div>';
	}
	$out .= '<label class="d4u-field"><span>Note for the customer (optional)</span><input name="note" maxlength="200" value="' . esc_attr( $mine && isset( $mine['note'] ) ? $mine['note'] : '' ) . '" placeholder="e.g. we have the same medicine from another company"></label>';
	$out .= '<p class="d4u-small">Leave the price empty to charge MRP. It can’t be more than MRP. Delivery, handling and any dawaPass discount are added the same for every pharmacy.</p>';
	return $out . '<button class="d4u-btn" type="submit">' . ( $mine ? 'Update my price' : 'Send my price' ) . '</button></form>';
}

/** Requests this pharmacy still has to price (for the badge). */
function d4u_quote_waiting( $uid ) {
	$n = 0;
	foreach ( wc_get_orders( array( 'type' => 'shop_order', 'status' => 'd4u-request', 'limit' => -1, 'meta_query' => array( array( 'key' => '_d4u_quote_ph', 'value' => (string) (int) $uid ) ) ) ) as $o ) { // phpcs:ignore
		$q  = d4u_quotes( $o );
		$n += isset( $q[ $uid ] ) && 'asked' === $q[ $uid ]['state'] ? 1 : 0;
	}
	return $n;
}
