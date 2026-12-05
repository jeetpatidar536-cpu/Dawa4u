<?php
/**
 * Item codes: every pharmacy's billing software uses its own codes and names
 * ("DOLO 650 TAB 15'S", code 10423). dawa4u turns them into one dawa4u style.
 *
 * 1. Raw data first: each stock upload is kept line by line as the pharmacy wrote it (code, name, salt, qty, batches).
 * 2. Convert: each of their items is linked to one dawa4u medicine (item code d4u-…).
 *    - Sure, used at once: a link the pharmacy already confirmed, their code is a dawa4u code, or the same name.
 *    - Not sure: we suggest the closest dawa4u medicines (name, salt, strength, common brand names) and a
 *      pharmacist confirms once. A suggestion is never used for orders until it is confirmed — wrong medicine = harm.
 *    - Confirmed links are remembered, so tomorrow's file converts by itself.
 * 3. Give back: "Your products in dawa4u style" (screen + CSV), and their own item code next to every order line.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'D4U_CODES_DB', '2' );
define( 'D4U_CODES_GOOD', 0.85 ); // "Good match" label and "Accept all good matches"
define( 'D4U_CODES_MIN', 0.5 );   // weaker than this is not suggested at all

function d4u_codes_table() {
	global $wpdb;
	return $wpdb->prefix . 'd4u_codes';
}

/** One row per item in a pharmacy's file. sku: NULL = not decided, '' = not on dawa4u, else the dawa4u item code. */
function d4u_codes_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t = d4u_codes_table();
	dbDelta(
		"CREATE TABLE $t (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		ph bigint(20) unsigned NOT NULL,
		k varchar(191) NOT NULL,
		code varchar(100) NOT NULL DEFAULT '',
		name varchar(255) NOT NULL DEFAULT '',
		salt varchar(255) NOT NULL DEFAULT '',
		pack varchar(100) NOT NULL DEFAULT '',
		mrp decimal(10,2) NOT NULL DEFAULT 0,
		qty int(11) NOT NULL DEFAULT 0,
		batches longtext NULL,
		sku varchar(100) NULL,
		how varchar(12) NOT NULL DEFAULT '',
		score float NOT NULL DEFAULT 0,
		sugg text NULL,
		seen bigint(20) NOT NULL DEFAULT 0,
		ai varchar(10) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		UNIQUE KEY ph_k (ph,k),
		KEY ph_sku (ph,sku)
		) " . $wpdb->get_charset_collate() . ';'
	);
	update_option( 'd4u_codes_db', D4U_CODES_DB );
}

add_action( 'init', function () {
	if ( D4U_CODES_DB !== get_option( 'd4u_codes_db' ) ) {
		d4u_codes_install();
	}
}, 5 );

/* ------------------------------------------------------------------ reading their file */

/**
 * Find the columns and read every item line, exactly as the pharmacy wrote it.
 * Lines of one item (several batches) are put together.
 *
 * @return array|WP_Error [ key => [ code, name, salt, qty, batches[] ] ]
 */
function d4u_codes_read( $rows ) {
	$norm = function ( $h ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $h ) );
	};
	$code_names = array( 'itemcode', 'dawa4ucode', 'sku', 'code', 'productcode', 'itemid', 'dawa4uitemcode', 'icode', 'itemno', 'productid', 'barcode' );
	$name_names = array( 'itemname', 'medicine', 'medicinename', 'name', 'product', 'productname', 'item', 'description', 'itemdescription', 'particulars', 'drugname', 'brand', 'brandname' );
	$salt_names = array( 'salt', 'saltname', 'composition', 'generic', 'genericname', 'content', 'contents', 'contains', 'molecule', 'drug' );
	$mrp_names  = array( 'mrp', 'mrprs', 'mrpperunit', 'mrpperpack', 'mrprate', 'maxretailprice' );
	$pack_names = array( 'pack', 'packing', 'packsize', 'unit', 'uom', 'packof' );
	$qty_names  = array( 'stock', 'yourstock', 'qty', 'quantity', 'closingstock', 'closing', 'closingqty', 'balance', 'balqty', 'balanceqty', 'currentstock', 'stockqty', 'availableqty', 'available', 'clqty', 'clstock' );

	$col = null;
	foreach ( array_slice( $rows, 0, 25, true ) as $i => $r ) {
		$c = array( 'code' => -1, 'name' => -1, 'salt' => -1, 'qty' => -1, 'batch' => -1, 'exp' => -1, 'mrp' => -1, 'pack' => -1 );
		foreach ( $r as $j => $cell ) {
			$h = $norm( $cell );
			if ( '' === $h ) {
				continue;
			}
			if ( $c['batch'] < 0 && in_array( $h, array( 'batch', 'batchno', 'batchnumber', 'bno', 'batchnum', 'lot', 'lotno' ), true ) ) {
				$c['batch'] = $j;
			} elseif ( $c['exp'] < 0 && 0 === strpos( $h, 'exp' ) ) {
				$c['exp'] = $j;
			} elseif ( $c['mrp'] < 0 && in_array( $h, $mrp_names, true ) ) {
				$c['mrp'] = $j;
			} elseif ( $c['pack'] < 0 && in_array( $h, $pack_names, true ) ) {
				$c['pack'] = $j;
			} elseif ( $c['code'] < 0 && in_array( $h, $code_names, true ) ) {
				$c['code'] = $j;
			} elseif ( $c['name'] < 0 && in_array( $h, $name_names, true ) ) {
				$c['name'] = $j;
			} elseif ( $c['salt'] < 0 && in_array( $h, $salt_names, true ) ) {
				$c['salt'] = $j;
			} elseif ( $c['qty'] < 0 && ( in_array( $h, $qty_names, true ) || ( false !== strpos( $h, 'stock' ) && false === strpos( $h, 'value' ) ) ) ) {
				$c['qty'] = $j;
			}
		}
		if ( $c['qty'] >= 0 && ( $c['code'] >= 0 || $c['name'] >= 0 ) ) {
			$col         = $c;
			$col['head'] = $i;
			break;
		}
	}
	if ( ! $col ) {
		return new WP_Error( 'd4u_cols', 'We couldn’t find the columns. The file needs a heading row with “Item name” (or “Item code”) and “Stock” (or “Qty”). Download the stock template to see the layout.' );
	}
	$get   = function ( $r, $k ) use ( $col ) {
		return $col[ $k ] >= 0 && isset( $r[ $col[ $k ] ] ) ? trim( (string) $r[ $col[ $k ] ] ) : '';
	};
	$items = array();
	foreach ( array_slice( $rows, $col['head'] + 1 ) as $r ) {
		$code = $get( $r, 'code' );
		$name = $get( $r, 'name' );
		if ( '' === $code && '' === $name ) {
			continue;
		}
		if ( preg_match( '/^(grand\s*|sub\s*)?total\b/i', '' !== $name ? $name : $code ) ) {
			continue; // the report's total line
		}
		if ( ! preg_match( '/-?\d+(\.\d+)?/', str_replace( ',', '', $get( $r, 'qty' ) ), $m ) ) {
			continue; // totals, notes, blank stock
		}
		$qty = max( 0, (int) floor( (float) $m[0] ) );
		$k   = '' !== $code ? 'c:' . strtolower( $code ) : 'n:' . d4u_name_key( $name );
		if ( 'n:' === $k ) {
			continue;
		}
		$k = substr( $k, 0, 191 );
		if ( ! isset( $items[ $k ] ) ) {
			if ( count( $items ) >= 20000 ) {
				break;
			}
			$items[ $k ] = array(
				'code'    => substr( $code, 0, 100 ),
				'name'    => substr( '' !== $name ? $name : $code, 0, 255 ),
				'salt'    => substr( $get( $r, 'salt' ), 0, 255 ),
				'pack'    => substr( $get( $r, 'pack' ), 0, 100 ),
				'mrp'     => 0,
				'qty'     => 0,
				'batches' => array(),
			);
		}
		$items[ $k ]['qty']      += $qty;
		$mrp                      = (float) preg_replace( '/[^0-9.]/', '', $get( $r, 'mrp' ) );
		$items[ $k ]['mrp']       = max( $items[ $k ]['mrp'], $mrp ); // MRP of the newest batch is usually the highest
		$items[ $k ]['batches'][] = array(
			'n' => $get( $r, 'batch' ),
			'e' => '' !== $get( $r, 'exp' ) ? d4u_parse_expiry( $get( $r, 'exp' ) ) : '',
			'q' => $qty,
		);
	}
	return $items;
}

/* ------------------------------------------------------------------ matching */

/** Common Indian brand names → the medicine inside. Only ever used to SUGGEST; a pharmacist confirms. */
function d4u_codes_brands() {
	return apply_filters(
		'd4u_codes_brands',
		array(
			'dolo' => 'paracetamol', 'calpol' => 'paracetamol', 'crocin' => 'paracetamol', 'pacimol' => 'paracetamol',
			'brufen' => 'ibuprofen', 'ibugesic' => 'ibuprofen',
			'mox' => 'amoxicillin', 'novamox' => 'amoxicillin',
			'azee' => 'azithromycin', 'azithral' => 'azithromycin', 'aziwok' => 'azithromycin',
			'cetzine' => 'cetirizine', 'okacet' => 'cetirizine', 'alerid' => 'cetirizine',
			'amlong' => 'amlodipine', 'amlokind' => 'amlodipine', 'amlopres' => 'amlodipine',
			'atorva' => 'atorvastatin', 'lipvas' => 'atorvastatin', 'storvas' => 'atorvastatin',
			'amaryl' => 'glimepiride', 'glimy' => 'glimepiride', 'glimestar' => 'glimepiride',
			'glycomet' => 'metformin', 'glyciphage' => 'metformin',
			'telma' => 'telmisartan', 'telmikind' => 'telmisartan',
			'pantocid' => 'pantoprazole', 'pan' => 'pantoprazole', 'pantop' => 'pantoprazole',
			'emeset' => 'ondansetron', 'ondem' => 'ondansetron', 'vomikind' => 'ondansetron',
			'limcee' => 'ascorbic', 'celin' => 'ascorbic',
			'shelcal' => 'calcium', 'calcimax' => 'calcium',
			'orofer' => 'ferrous', 'electral' => 'oral rehydration', 'candid' => 'clotrimazole',
			'betadine' => 'povidone iodine', 'dettol' => 'chloroxylenol', 'volini' => 'diclofenac',
			'digene' => 'antacid', 'gelusil' => 'antacid', 'uprise' => 'cholecalciferol', 'calcirol' => 'cholecalciferol',
		)
	);
}

/** Strengths in a name or salt: "650mg", "0.65%", "60000iu", "5ml". */
function d4u_codes_strengths( $text ) {
	$text = preg_replace( '/(\d),(\d{3})/', '$1$2', strtolower( (string) $text ) );
	$text = preg_replace( '/(\d+)\s*k\b/', '${1}000 iu', $text ); // "60K" vitamin D3
	preg_match_all( '/(\d+(?:\.\d+)?)\s*(mg|mcg|gm|g|ml|iu|%)(?![a-z])/', $text, $m, PREG_SET_ORDER );
	$out = array();
	foreach ( $m as $x ) {
		$u     = 'gm' === $x[2] ? 'g' : $x[2];
		$out[] = ( (float) $x[1] ) . $u;
	}
	return array_values( array_unique( $out ) );
}

/** The words that say WHAT a medicine is (no strengths, numbers or filler). */
function d4u_codes_words( $text ) {
	$stop  = array( 'and', 'with', 'of', 'for', 'the', 'plus', 'daily', 'mg', 'ml', 'g', 'iu', 'mcg', 'pack', 'box', 'unit', 'units', 'tube', 'can', 'roll', 'kit', 'x' );
	$words = array();
	foreach ( preg_split( '/[^a-z]+/', strtolower( remove_accents( d4u_name_key( (string) $text ) ) ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
		if ( strlen( $w ) > 1 && ! in_array( $w, $stop, true ) ) {
			$words[ $w ] = true;
		}
	}
	return array_keys( $words );
}

/** Same word, allowing one typing mistake in long words ("paracetmol"). */
function d4u_codes_word_in( $w, $list ) {
	foreach ( $list as $x ) {
		if ( $w === $x || ( strlen( $w ) >= 6 && strlen( $x ) >= 6 && levenshtein( $w, $x ) <= 1 ) ) {
			return true;
		}
	}
	return false;
}

/** dawa4u medicines, prepared for matching. */
/** Forget the prepared list (after AI adds a medicine). */
function d4u_codes_catalog_reset() {
	$GLOBALS['d4u_codes_cat'] = null;
	unset( $GLOBALS['d4u_sellable'] );
}

function d4u_codes_catalog() {
	$cat = isset( $GLOBALS['d4u_codes_cat'] ) ? $GLOBALS['d4u_codes_cat'] : null;
	if ( null !== $cat ) {
		return $cat;
	}
	$cat  = array( 'items' => array(), 'names' => array() );
	$seen = array();
	foreach ( d4u_sellable_products() as $sku => $p ) {
		$salt = (string) get_post_meta( $p->get_id(), '_d4u_salt', true );
		$key  = d4u_name_key( $p->get_name() );
		$cat['items'][ $sku ] = array(
			'name'  => $p->get_name(),
			'salt'  => $salt,
			'pack'  => (string) get_post_meta( $p->get_id(), '_d4u_pack', true ),
			'mrp'   => (float) $p->get_price(),
			'nw'    => d4u_codes_words( $p->get_name() ),
			'sw'    => d4u_codes_words( $salt ),
			'str'   => d4u_codes_strengths( $p->get_name() . ' ' . $salt ),
		);
		if ( '' !== $key ) {
			$seen[ $key ]         = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1;
			$cat['names'][ $key ] = $sku;
		}
	}
	foreach ( $seen as $key => $n ) {
		if ( $n > 1 ) {
			unset( $cat['names'][ $key ] ); // two medicines with the same name: only a code can tell them apart
		}
	}
	$GLOBALS['d4u_codes_cat'] = $cat;
	return $cat;
}

/** Dosage form named in a text: injection, capsule, tablet, liquid, topical, drops, inhaler — or ''. */
function d4u_codes_form( $text ) {
	$w = strtolower( (string) $text ); // "INJ.", "1VIAL", "15CAP": letters next to digits or dots still count
	$forms = array(
		'injection' => 'inj|injection|vial|vials|amp|ampoule|ampule|infusion|prefilled',
		'capsule'   => 'cap|caps|capsule|capsules',
		'tablet'    => 'tab|tabs|tablet|tablets',
		'liquid'    => 'syp|syrup|susp|suspension|liquid|solution|elixir',
		'topical'   => 'cream|gel|oint|ointment|lotion',
		'drops'     => 'drop|drops',
		'inhaler'   => 'inhaler|rotacap|rotacaps|respule|respules',
	);
	foreach ( $forms as $f => $re ) {
		if ( preg_match( '/(?<![a-z])(' . $re . ')(?![a-z])/', $w ) ) {
			return $f;
		}
	}
	return '';
}

/** Closest dawa4u medicines for one of their items: [ [sku, score], … ] best first. */
function d4u_codes_suggest( $name, $salt ) {
	$cat   = d4u_codes_catalog();
	$words = array_merge( d4u_codes_words( $name ), d4u_codes_words( $salt ) );
	foreach ( d4u_codes_brands() as $brand => $generic ) {
		if ( in_array( $brand, $words, true ) ) {
			$words = array_merge( $words, explode( ' ', $generic ) );
		}
	}
	$str = d4u_codes_strengths( $name . ' ' . $salt );
	$num = array(); // "AZEE 500", "PAN 40": a bare number in a brand name is its strength
	if ( ! $str ) {
		foreach ( explode( ' ', d4u_name_key( preg_replace( '/(\d),(\d{3})/', '$1$2', (string) $name ) ) ) as $w ) {
			if ( preg_match( '/^\d+(\.\d+)?$/', $w ) ) {
				$num[] = (float) $w;
			}
		}
	}
	// "GLYCOMET 500 SR", "PAN D", "TELMA H": another release form or a combination — never a "good match".
	$variant = false;
	foreach ( explode( ' ', d4u_name_key( $name ) ) as $w ) {
		if ( in_array( $w, array( 'sr', 'er', 'xr', 'cr', 'mr', 'od', 'xl', 'la', 'cd', 'ds', 'forte', 'plus', 'duo', 'trio', 'xt', 'ct', 'cv', 'ls', 'gp', 'mf', 'lc', 'am', 'kid', 'kids', 'junior', 'dsr', 'combi', 'max' ), true ) || preg_match( '/^[a-z]$/', $w ) ) {
			$variant = true;
		}
	}
	$form = d4u_codes_form( $name );
	$out  = array();
	foreach ( $cat['items'] as $sku => $c ) {
		$theirs_form = $form ? d4u_codes_form( $c['name'] . ' ' . $c['pack'] ) : '';
		if ( $form && $theirs_form && $form !== $theirs_form ) {
			continue; // "MOX 500 INJ" is not Amoxicillin 500 mg capsules
		}
		$hit = function ( $list ) use ( $words ) {
			if ( ! $list ) {
				return 0;
			}
			$n = 0;
			foreach ( $list as $w ) {
				$n += d4u_codes_word_in( $w, $words ) ? 1 : 0;
			}
			return $n / count( $list );
		};
		$base = max( $hit( $c['nw'] ), 0.95 * $hit( $c['sw'] ) );
		if ( $base <= 0 ) {
			continue;
		}
		if ( ! $c['str'] && ! $str ) {
			$f = 1;
		} elseif ( $c['str'] && ! $str && $num ) {
			$cn = array_map( 'floatval', $c['str'] );
			if ( ! array_intersect( $cn, $num ) ) {
				continue; // "AZEE 250" is not Azithromycin 500 mg
			}
			$f = 0.95;
		} elseif ( $c['str'] && ! $str ) {
			$f = 0.75; // their name has no strength: could be any
		} elseif ( ! $c['str'] ) {
			$f = 0.85;
		} elseif ( ! array_diff( $c['str'], $str ) && ! array_diff( $str, $c['str'] ) ) {
			$f = 1;
		} elseif ( array_intersect( $c['str'], $str ) ) {
			$f = 0.7;
		} else {
			continue; // different strength is a different medicine
		}
		$s = round( $base * $f, 3 );
		if ( $variant ) {
			$s = min( $s, 0.6 );
		}
		if ( $s >= D4U_CODES_MIN ) {
			$out[] = array( $sku, $s );
		}
	}
	usort( $out, function ( $a, $b ) {
		return $b[1] <=> $a[1];
	} );
	return array_slice( $out, 0, 3 );
}

/**
 * Decide one item. Returns [ sku|null, how, score, suggestions ].
 * how: you (pharmacy chose) · code (their code is a dawa4u code) · name (same name) · '' (not decided).
 */
function d4u_codes_decide( $item, $old ) {
	$cat = d4u_codes_catalog();
	if ( $old && 'you' === $old['how'] && ( '' === $old['sku'] || isset( $cat['items'][ $old['sku'] ] ) ) ) {
		return array( $old['sku'], 'you', 1, array() );
	}
	$code = strtolower( $item['code'] );
	foreach ( array_keys( $cat['items'] ) as $sku ) {
		if ( '' !== $code && strtolower( $sku ) === $code ) {
			return array( $sku, 'code', 1, array() );
		}
	}
	$key = d4u_name_key( $item['name'] );
	if ( '' !== $key && isset( $cat['names'][ $key ] ) ) {
		return array( $cat['names'][ $key ], 'name', 1, array() );
	}
	$sugg = d4u_codes_suggest( $item['name'], $item['salt'] );
	return array( null, '', $sugg ? $sugg[0][1] : 0, $sugg );
}

/** Their saved rows: [ k => row ]. */
function d4u_codes_rows( $uid, $where = '', $args = array() ) {
	global $wpdb;
	$t   = d4u_codes_table();
	$sql = $wpdb->prepare( "SELECT * FROM $t WHERE ph = %d", $uid ) . ( $where ? ' AND ' . $where : '' ); // phpcs:ignore
	$out = array();
	foreach ( (array) $wpdb->get_results( $sql . ( isset( $args['order'] ) ? ' ORDER BY ' . $args['order'] : '' ) . ( isset( $args['limit'] ) ? ' LIMIT ' . (int) $args['offset'] . ', ' . (int) $args['limit'] : '' ), ARRAY_A ) as $r ) { // phpcs:ignore
		$out[ $r['k'] ] = $r;
	}
	return $out;
}

/**
 * Take a new stock file: keep the raw lines, convert to dawa4u codes, rebuild the stock dawa4u uses.
 *
 * @return array|WP_Error counts: items, linked, check, none
 */
function d4u_codes_upload( $uid, $rows ) {
	global $wpdb;
	$items = d4u_codes_read( $rows );
	if ( is_wp_error( $items ) ) {
		return $items;
	}
	if ( ! $items ) {
		return new WP_Error( 'd4u_empty', 'No item lines with a stock number were found in the file.' );
	}
	$now = time();
	$old = d4u_codes_rows( $uid );
	$t   = d4u_codes_table();
	$vals = array();
	foreach ( $items as $k => $it ) {
		$was = isset( $old[ $k ] ) ? $old[ $k ] : null;
		list( $sku, $how, $score, $sugg ) = d4u_codes_decide( $it, $was );
		$ai = '';
		if ( null === $sku && $was && in_array( $was['how'], array( 'ai', 'new' ), true ) && '' !== (string) $was['sku'] ) {
			list( $sku, $how ) = array( $was['sku'], $was['how'] ); // AI already linked it: keep, no new AI call
		} elseif ( null === $sku && function_exists( 'd4u_ai_on' ) && d4u_ai_on() ) { // every unsure line, zero stock too

			$seen_ai = d4u_ai_cache_get( $it['name'] );
			$ai      = $seen_ai && ( 'other' === $seen_ai['kind'] || '' === $seen_ai['generic'] ) ? 'done' : 'queue'; // AI reads it in the background (once)
		}
		$vals[] = $wpdb->prepare(
			'(%d, %s, %s, %s, %s, %s, %f, %d, %s, ' . ( null === $sku ? 'NULL' : '%s' ) . ', %s, %f, %s, %d, %s)',
			array_merge(
				array( $uid, $k, $it['code'], $it['name'], $it['salt'], $it['pack'], $it['mrp'], $it['qty'], wp_json_encode( $it['batches'] ) ),
				null === $sku ? array() : array( $sku ),
				array( $how, $score, $sugg ? wp_json_encode( $sugg ) : '', $now, $ai )
			)
		);
	}
	foreach ( array_chunk( $vals, 300 ) as $chunk ) {
		$wpdb->query( "INSERT INTO $t (ph, k, code, name, salt, pack, mrp, qty, batches, sku, how, score, sugg, seen, ai) VALUES " . implode( ',', $chunk ) . ' ON DUPLICATE KEY UPDATE code = VALUES(code), name = VALUES(name), salt = VALUES(salt), pack = VALUES(pack), mrp = VALUES(mrp), qty = VALUES(qty), batches = VALUES(batches), sku = VALUES(sku), how = VALUES(how), score = VALUES(score), sugg = VALUES(sugg), seen = VALUES(seen), ai = VALUES(ai)' ); // phpcs:ignore
	}
	update_user_meta( $uid, 'd4u_raw_at', $now );
	update_user_meta( $uid, 'd4u_raw_count', count( $items ) );
	d4u_codes_rebuild_stock( $uid );
	if ( function_exists( 'd4u_ai_kick' ) ) {
		d4u_ai_kick( $uid );
	}
	return d4u_codes_counts( $uid );
}

/** Stock dawa4u uses = their latest file's lines that are linked to a dawa4u medicine. */
function d4u_codes_rebuild_stock( $uid ) {
	$at  = (int) get_user_meta( $uid, 'd4u_raw_at', true );
	$raw = array();
	foreach ( d4u_codes_rows( $uid, "sku IS NOT NULL AND sku <> '' AND seen = " . $at ) as $r ) {
		$b = json_decode( (string) $r['batches'], true );
		foreach ( is_array( $b ) ? $b : array() as $x ) {
			$raw[ $r['sku'] ][] = $x;
		}
	}
	$stock = array();
	foreach ( $raw as $sku => $batches ) {
		$stock[ $sku ] = d4u_stock_entry( $batches );
	}
	d4u_stock_save( $uid, $stock, 'file' );
	if ( $at ) {
		update_user_meta( $uid, 'd4u_stock_at', $at ); // the stock is as old as the file, not as the last click
	}
	return $stock;
}

function d4u_codes_counts( $uid ) {
	global $wpdb;
	$t  = d4u_codes_table();
	$at = (int) get_user_meta( $uid, 'd4u_raw_at', true );
	$r  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS items, SUM(sku IS NOT NULL AND sku <> '') AS linked, SUM(sku IS NULL AND sugg <> '') AS chk, SUM(ai = 'queue') AS q, SUM(how = 'new') AS added, SUM(sku = '' OR ( sku IS NULL AND ( sugg = '' OR sugg IS NULL ) AND ai <> 'queue' )) AS nn FROM $t WHERE ph = %d AND seen = %d", $uid, $at ), ARRAY_A ); // phpcs:ignore
	$n  = array(
		'items'  => (int) $r['items'],
		'linked' => (int) $r['linked'],
		'check'  => (int) $r['chk'],
		'queue'  => (int) $r['q'],
		'added'  => (int) $r['added'],
	);
	$n['none'] = (int) $r['nn'];
	return $n;
}

/** Their own item code for a dawa4u medicine (for orders): the confirmed one first. */
function d4u_codes_theirs( $uid, $sku ) {
	static $cache = array();
	if ( ! $uid || '' === (string) $sku ) {
		return '';
	}
	if ( ! isset( $cache[ $uid ] ) ) {
		global $wpdb;
		$t             = d4u_codes_table();
		$cache[ $uid ] = array();
		$rows          = $wpdb->get_results( $wpdb->prepare( "SELECT sku, code, name, how FROM $t WHERE ph = %d AND sku IS NOT NULL AND sku <> '' ORDER BY (how = 'you') DESC, seen DESC, id ASC", $uid ), ARRAY_A ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $cache[ $uid ][ $r['sku'] ] ) ) {
				$cache[ $uid ][ $r['sku'] ] = array( 'code' => $r['code'], 'name' => $r['name'] );
			}
		}
	}
	return isset( $cache[ $uid ][ $sku ] ) ? $cache[ $uid ][ $sku ] : '';
}

/** dawa4u code for one of their codes (API stock with "your_code"). */
function d4u_codes_sku_for( $uid, $code ) {
	global $wpdb;
	$t = d4u_codes_table();
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT sku FROM $t WHERE ph = %d AND k = %s AND sku IS NOT NULL AND sku <> ''", $uid, 'c:' . strtolower( trim( (string) $code ) ) ) ); // phpcs:ignore
}

/* ------------------------------------------------------------------ pharmacist decisions */

function d4u_do_ph_codes() {
	global $wpdb;
	$uid = d4u_connect_uid();
	$t   = d4u_codes_table();
	$cat = d4u_codes_catalog();
	$op  = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : 'save'; // phpcs:ignore
	$n   = 0;
	if ( 'good' === $op ) { // accept every good match on this page
		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : array(); // phpcs:ignore
		foreach ( $ids as $id ) {
			$r = $wpdb->get_row( $wpdb->prepare( "SELECT sugg FROM $t WHERE id = %d AND ph = %d AND sku IS NULL", $id, $uid ), ARRAY_A ); // phpcs:ignore
			$s = $r ? json_decode( (string) $r['sugg'], true ) : null;
			if ( $s && $s[0][1] >= D4U_CODES_GOOD && isset( $cat['items'][ $s[0][0] ] ) ) {
				$n += (int) $wpdb->update( $t, array( 'sku' => $s[0][0], 'how' => 'you', 'ai' => 'done' ), array( 'id' => $id, 'ph' => $uid ) );
			}
		}
	} else {
		$pick = isset( $_POST['m'] ) ? (array) wp_unslash( $_POST['m'] ) : array(); // phpcs:ignore
		foreach ( isset( $_POST['o'] ) ? (array) wp_unslash( $_POST['o'] ) : array() as $id => $v ) { // phpcs:ignore -- "Another dawa4u medicine…" beats a radio
			if ( '' !== (string) $v ) {
				$pick[ $id ] = $v;
			}
		}
		foreach ( $pick as $id => $v ) {
			$v = sanitize_text_field( (string) $v );
			if ( '' === $v ) {
				continue; // not chosen yet
			}
			if ( '__undo' === $v ) {
				$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE $t SET sku = NULL, how = '' WHERE id = %d AND ph = %d", absint( $id ), $uid ) ); // phpcs:ignore
				continue;
			}
			$sku = '__none' === $v ? '' : $v;
			if ( '' !== $sku && ! isset( $cat['items'][ $sku ] ) ) {
				continue;
			}
			$n += (int) $wpdb->update( $t, array( 'sku' => $sku, 'how' => 'you', 'ai' => 'done' ), array( 'id' => absint( $id ), 'ph' => $uid ) );
		}
	}
	// Medicines the AI added (from Google or the file): the pharmacy can fix the name, MRP and prescription flag.
	foreach ( isset( $_POST['e'] ) ? (array) wp_unslash( $_POST['e'] ) : array() as $id => $e ) { // phpcs:ignore
		$sku = (string) $wpdb->get_var( $wpdb->prepare( "SELECT sku FROM $t WHERE id = %d AND ph = %d", absint( $id ), $uid ) ); // phpcs:ignore -- only items in this pharmacy's own file
		$n  += d4u_codes_fix_added( $sku, (array) $e, $uid ) ? 1 : 0;
	}
	d4u_codes_rebuild_stock( $uid );
	d4u_back( $n ? sprintf( _n( 'Saved %d item. Next time it converts by itself.', 'Saved %d items. Next time they convert by themselves.', $n ), $n ) : 'Nothing changed — choose a dawa4u medicine for an item first.', $n ? 'ok' : 'error' );
}

/** Save a pharmacy's fix to a medicine the AI added. Their MRP wins over a Google price from then on. */
function d4u_codes_fix_added( $sku, $e, $uid ) {
	$id = $sku ? wc_get_product_id_by_sku( $sku ) : 0;
	$p  = $id ? wc_get_product( $id ) : null;
	if ( ! $p || ! $p->get_meta( '_d4u_ai_added' ) ) {
		return false; // only medicines the AI added; dawa4u's own list is changed by the dawa4u team
	}
	$changed = false;
	$name    = isset( $e['name'] ) ? trim( sanitize_text_field( (string) $e['name'] ) ) : '';
	if ( '' !== $name && $name !== $p->get_name() && strlen( $name ) <= 150 ) {
		$p->set_name( $name );
		$changed = true;
	}
	$mrp = isset( $e['mrp'] ) && is_numeric( $e['mrp'] ) ? round( (float) $e['mrp'], 2 ) : 0;
	if ( $mrp >= 1 && $mrp <= 200000 && abs( $mrp - (float) $p->get_regular_price() ) > 0.001 ) {
		$p->set_regular_price( (string) $mrp );
		$p->update_meta_data( '_d4u_mrp_src', 'you' );
		if ( 'draft' === $p->get_status() ) {
			$p->set_status( 'publish' );
		}
		$changed = true;
	}
	$rx = ! empty( $e['rx'] ) ? 'yes' : 'no';
	if ( isset( $e['seen'] ) && $rx !== ( 'no' === $p->get_meta( '_d4u_rx' ) ? 'no' : 'yes' ) ) {
		$p->update_meta_data( '_d4u_rx', $rx );
		$changed = true;
	}
	if ( $changed ) {
		$p->update_meta_data( '_d4u_fixed_by', (int) $uid );
		$p->update_meta_data( '_d4u_fixed_at', time() );
		$p->save();
		d4u_codes_catalog_reset();
	}
	return $changed;
}

/** The small "fix it" fields under a medicine the AI added. */
function d4u_codes_fix_fields( $row_id, $sku ) {
	$id = $sku ? wc_get_product_id_by_sku( $sku ) : 0;
	$p  = $id ? wc_get_product( $id ) : null;
	if ( ! $p || ! $p->get_meta( '_d4u_ai_added' ) ) {
		return '';
	}
	$src  = (string) $p->get_meta( '_d4u_mrp_src' );
	$from = array( 'web' => 'MRP found on Google — please check', 'file' => 'MRP from a stock file', 'you' => 'MRP set by a pharmacy' );
	$f    = 'e[' . (int) $row_id . ']';
	$out  = '<details class="d4p-codes__fix"' . ( 'web' === $src || 'draft' === $p->get_status() ? ' open' : '' ) . '><summary class="d4u-small">Added by AI' . ( isset( $from[ $src ] ) ? ' · ' . esc_html( $from[ $src ] ) : ( 'draft' === $p->get_status() ? ' · no MRP yet, hidden from customers' : '' ) ) . ' — change it</summary>';
	$out .= '<label class="d4u-small">Name <input name="' . $f . '[name]" value="' . esc_attr( $p->get_name() ) . '" maxlength="150"></label> ';
	$out .= '<label class="d4u-small">MRP ₹ <input name="' . $f . '[mrp]" type="number" min="1" max="200000" step="0.01" value="' . esc_attr( $p->get_regular_price() ) . '" style="width:7em"></label> ';
	$out .= '<input type="hidden" name="' . $f . '[seen]" value="1"><label class="d4u-small"><input type="checkbox" name="' . $f . '[rx]" value="1"' . checked( 'no' !== $p->get_meta( '_d4u_rx' ), true, false ) . '> Needs prescription</label>';
	return $out . '</details>';
}

/** Live AI panel: numbers update every 2 seconds while the AI checks the stock file. */
function d4u_ai_live_panel( $c ) {
	$box = function ( $k, $label ) {
		return '<div class="d4p-live__n"><b data-k="' . esc_attr( $k ) . '">0</b><span>' . esc_html( $label ) . '</span></div>';
	};
	$out  = '<section class="d4u-card d4p-live" data-d4p-stay data-live="' . esc_url( WC_AJAX::get_endpoint( 'd4u_ai_live' ) ) . '">';
	$out .= '<div class="d4p-live__head"><span class="d4p-live__dot"></span><strong class="d4p-live__title">AI is checking your stock</strong> <span class="d4p-live__model d4u-small d4p-mute"></span></div>';
	$out .= '<div class="d4p-live__bar"><i style="width:' . ( $c['items'] ? (int) round( 100 * ( $c['items'] - $c['queue'] ) / $c['items'] ) : 0 ) . '%"></i></div>';
	$out .= '<p class="d4p-live__state d4u-small">' . esc_html( number_format_i18n( $c['queue'] ) ) . ' lines left.</p>';
	$out .= '<div class="d4p-live__nums">' . $box( 'done', 'Checked now' ) . $box( 'left', 'Left' ) . $box( 'linked', 'Linked' ) . $box( 'added', 'Added new' ) . $box( 'web', 'MRP from Google' ) . $box( 'check', 'For you to check' ) . '</div>';
	$out .= '<ol class="d4p-live__feed" aria-live="polite"></ol>';
	return $out . '</section>';
}

/* ------------------------------------------------------------------ "Item codes" screen */

function d4u_codes_med_label( $sku ) {
	$cat = d4u_codes_catalog();
	if ( ! isset( $cat['items'][ $sku ] ) ) {
		return $sku;
	}
	$c = $cat['items'][ $sku ];
	return $c['name'] . ( $c['pack'] ? ' · ' . $c['pack'] : '' ) . ' · ₹' . wc_format_decimal( $c['mrp'], 2 );
}

function d4u_codes_select( $id, $field = 'm' ) {
	$cat = d4u_codes_catalog();
	$out = '<select name="' . esc_attr( $field ) . '[' . (int) $id . ']" class="d4p-codes__sel" aria-label="Another dawa4u medicine"><option value="">Another dawa4u medicine…</option>';
	foreach ( $cat['items'] as $sku => $c ) {
		$out .= '<option value="' . esc_attr( $sku ) . '">' . esc_html( $c['name'] . ( $c['pack'] ? ' — ' . $c['pack'] : '' ) ) . '</option>';
	}
	return $out . '</select>';
}

function d4u_ph_view_codes( $uid, $boss ) {
	$out = d4u_ph_view_head( 'Item codes', 'Your billing software has its own codes and names. dawa4u keeps them and links each of your items to one dawa4u medicine — you check the unsure ones once, then it is automatic.' );
	if ( $boss ) {
		return $out . '<div class="d4u-card"><p class="d4u-small">Each pharmacy links its own item codes on this screen after it uploads stock.</p></div>';
	}
	$at = (int) get_user_meta( $uid, 'd4u_raw_at', true );
	if ( ! $at ) {
		return $out . d4u_ph_empty( 'plug', 'Upload your stock file first', 'Go to Billing software and drop the stock file from your billing software. Your items appear here, linked to dawa4u.' ) . '<p><a class="d4u-btn" href="' . esc_url( d4u_ph_url( 'connect' ) ) . '">Go to Billing software</a></p>';
	}
	$c    = d4u_codes_counts( $uid );
	$show = isset( $_GET['show'] ) ? sanitize_key( $_GET['show'] ) : ( $c['check'] ? 'check' : 'linked' ); // phpcs:ignore
	$show = in_array( $show, array( 'check', 'linked', 'none' ), true ) ? $show : 'check';
	$page = max( 1, isset( $_GET['pg'] ) ? absint( $_GET['pg'] ) : 1 ); // phpcs:ignore
	$per  = 60;

	$out .= '<div class="d4p-glance">';
	$out .= '<span class="d4p-chip"><span class="d4p-dot is-on"></span>' . esc_html( number_format_i18n( $c['items'] ) ) . ' items in your file <span class="d4p-mute">· ' . esc_html( d4u_ph_when( $at ) ) . '</span></span>';
	$out .= '<span class="d4p-chip is-on"><span class="d4p-dot is-on"></span>' . esc_html( number_format_i18n( $c['linked'] ) ) . ' linked to dawa4u</span>';
	if ( $c['check'] ) {
		$out .= '<span class="d4p-chip is-old"><span class="d4p-dot is-old"></span>' . esc_html( number_format_i18n( $c['check'] ) ) . ' to check</span>';
	}
	if ( $c['added'] ) {
		$out .= '<span class="d4p-chip is-on"><span class="d4p-dot is-on"></span>' . esc_html( number_format_i18n( $c['added'] ) ) . ' new medicines added to dawa4u</span>';
	}
	$out .= '</div>';
	$live = function_exists( 'd4u_ai_live' ) ? d4u_ai_live( $uid ) : array();
	if ( function_exists( 'd4u_ai_on' ) && d4u_ai_on() && ( $c['queue'] || ( ! empty( $live['end'] ) && time() - (int) $live['end'] < 900 ) ) ) {
		$out .= d4u_ai_live_panel( $c );
	}

	$out .= '<div class="d4u-card d4p-codes__get"><div><strong>Your products in dawa4u style</strong><p class="d4u-small d4p-mute">Your item code and name next to the dawa4u item code, medicine, pack, MRP and your stock. Import it into your billing software once, or keep it for reference.</p></div>';
	$out .= '<a class="d4u-btn" href="' . esc_url( d4u_export_url( 'codes' ) ) . '">Download (CSV)</a></div>';

	$tabs = array(
		'check'  => array( 'To check', $c['check'] ),
		'linked' => array( 'Linked', $c['linked'] ),
		'none'   => array( 'Not on dawa4u', $c['none'] ),
	);
	$out .= '<nav class="d4u-tabs d4p-codes__tabs">';
	foreach ( $tabs as $k => $v ) {
		$out .= '<a class="' . ( $k === $show ? 'on' : '' ) . '" href="' . esc_url( add_query_arg( array( 'tab' => 'codes', 'show' => $k ), d4u_ph_url() ) ) . '">' . esc_html( $v[0] ) . ' <span class="d4p-mute">' . esc_html( number_format_i18n( $v[1] ) ) . '</span></a>';
	}
	$out .= '</nav>';

	$where = array(
		'check'  => "seen = $at AND sku IS NULL AND sugg <> ''",
		'linked' => "seen = $at AND sku IS NOT NULL AND sku <> ''",
		'none'   => "seen = $at AND ai <> 'queue' AND ( sku = '' OR ( sku IS NULL AND ( sugg = '' OR sugg IS NULL ) ) )",
	);
	$order = array(
		'check'  => 'score DESC, name ASC',
		'linked' => 'name ASC',
		'none'   => 'name ASC',
	);
	$rows = d4u_codes_rows( $uid, $where[ $show ], array( 'order' => $order[ $show ], 'limit' => $per, 'offset' => ( $page - 1 ) * $per ) );
	if ( ! $rows ) {
		$empty = array(
			'check'  => array( 'Nothing to check', 'Every item is either linked or not sold on dawa4u.' ),
			'linked' => array( 'Nothing linked yet', 'Check the suggested matches under “To check”.' ),
			'none'   => array( 'Nothing here', 'All your items are linked or waiting for a check.' ),
		);
		return $out . d4u_ph_empty( 'pill', $empty[ $show ][0], $empty[ $show ][1] );
	}

	if ( 'check' === $show ) {
		$out .= '<p class="d4u-small">These look like dawa4u medicines but we are not sure. ' . ( function_exists( 'd4u_ai_on' ) && d4u_ai_on() ? 'The AI checks each one on Google and links it or adds it by itself — you don’t have to. If you want, pick the right one yourself; your choice always wins.' : 'Pick the right one — or “Not on dawa4u”. They are not used for orders until you check them. Look at the strength and pack.' ) . '</p>';
		$good = array();
		$out .= d4u_form_open( 'ph_codes', 'd4p-codes' ) . '<input type="hidden" name="op" value="save">';
		foreach ( $rows as $r ) {
			$sugg = json_decode( (string) $r['sugg'], true );
			$sugg = is_array( $sugg ) ? $sugg : array();
			if ( $sugg && $sugg[0][1] >= D4U_CODES_GOOD ) {
				$good[] = (int) $r['id'];
			}
			$out .= '<fieldset class="d4p-codes__item"><legend>' . ( 'queue' === $r['ai'] ? '<span class="d4p-codes__ai d4u-small">AI is checking this on Google — you can still choose yourself</span><br>' : '' ) . '<strong>' . esc_html( $r['name'] ) . '</strong>' . ( '' !== $r['code'] ? ' <span class="d4p-mute">· your code ' . esc_html( $r['code'] ) . '</span>' : '' ) . ' <span class="d4p-mute">· stock ' . (int) $r['qty'] . '</span>' . ( '' !== $r['salt'] ? '<br><span class="d4u-small d4p-mute">' . esc_html( $r['salt'] ) . '</span>' : '' ) . '</legend>';
			foreach ( $sugg as $s ) {
				$out .= '<label class="d4p-codes__opt"><input type="radio" name="m[' . (int) $r['id'] . ']" value="' . esc_attr( $s[0] ) . '"><span>' . esc_html( d4u_codes_med_label( $s[0] ) ) . ' <span class="d4p-codes__sku">' . esc_html( $s[0] ) . '</span></span><span class="d4p-codes__fit ' . ( $s[1] >= D4U_CODES_GOOD ? 'is-good' : '' ) . '">' . ( $s[1] >= D4U_CODES_GOOD ? 'Good match' : 'Maybe' ) . '</span></label>';
			}
			$out .= '<label class="d4p-codes__opt"><input type="radio" name="m[' . (int) $r['id'] . ']" value="__none"><span>Not on dawa4u</span></label>';
			$out .= '<div class="d4p-codes__other">' . d4u_codes_select( (int) $r['id'], 'o' ) . '</div></fieldset>';
		}
		$out .= '<div class="d4p-row-btns d4p-codes__save"><button class="d4u-btn" type="submit">Save my choices</button></div></form>';
		if ( $good ) {
			$out .= d4u_form_open( 'ph_codes', 'd4u-inline' ) . '<input type="hidden" name="op" value="good">';
			foreach ( $good as $id ) {
				$out .= '<input type="hidden" name="ids[]" value="' . (int) $id . '">';
			}
			$out .= '<button class="d4u-btn d4u-btn--ghost" type="submit">Accept all ' . count( $good ) . ' good matches on this page</button></form>';
		}
	} else {
		$out .= d4u_form_open( 'ph_codes', 'd4p-codes' ) . '<input type="hidden" name="op" value="save">';
		$out .= '<div class="d4p-tablewrap"><table class="d4p-table d4p-codes__table"><thead><tr><th>Your code</th><th>Your item</th><th>Stock</th><th>' . ( 'linked' === $show ? 'dawa4u item code → medicine' : 'Link to dawa4u' ) . '</th><th></th></tr></thead><tbody>';
		$how = array( 'you' => 'checked by you', 'code' => 'same code', 'name' => 'same name', 'ai' => 'matched by AI', 'new' => 'new medicine added by AI' );
		foreach ( $rows as $r ) {
			$out .= '<tr><td><code>' . esc_html( '' !== $r['code'] ? $r['code'] : '—' ) . '</code></td><td>' . esc_html( $r['name'] ) . '</td><td>' . (int) $r['qty'] . '</td>';
			if ( 'linked' === $show ) {
				$out .= '<td><code>' . esc_html( $r['sku'] ) . '</code> ' . esc_html( d4u_codes_med_label( $r['sku'] ) ) . ' <span class="d4p-mute d4u-small">· ' . esc_html( isset( $how[ $r['how'] ] ) ? $how[ $r['how'] ] : '' ) . '</span>' . d4u_codes_fix_fields( (int) $r['id'], $r['sku'] ) . '</td>';
				$out .= '<td><select name="m[' . (int) $r['id'] . ']" class="d4p-codes__sel"><option value="">Keep</option><option value="__undo">Wrong — check again</option><option value="__none">Not on dawa4u</option></select></td>';
			} else {
				$out .= '<td>' . d4u_codes_select( (int) $r['id'] ) . '</td><td>' . ( '' === $r['sku'] ? '<span class="d4p-mute d4u-small">you said not on dawa4u</span>' : '' ) . '</td>';
			}
			$out .= '</tr>';
		}
		$out .= '</tbody></table></div><div class="d4p-row-btns d4p-codes__save"><button class="d4u-btn" type="submit">Save changes</button></div></form>';
	}
	$total = $tabs[ $show ][1];
	if ( $total > $per ) {
		$out .= '<p class="d4p-codes__pages d4u-small">';
		if ( $page > 1 ) {
			$out .= '<a href="' . esc_url( add_query_arg( array( 'tab' => 'codes', 'show' => $show, 'pg' => $page - 1 ), d4u_ph_url() ) ) . '">← Previous</a> ';
		}
		$out .= 'Page ' . $page . ' of ' . (int) ceil( $total / $per );
		if ( $page * $per < $total ) {
			$out .= ' <a href="' . esc_url( add_query_arg( array( 'tab' => 'codes', 'show' => $show, 'pg' => $page + 1 ), d4u_ph_url() ) ) . '">Next →</a>';
		}
		$out .= '</p>';
	}
	return $out;
}
