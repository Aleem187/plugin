<?php
/**
 * OrderCanon test-suite (MOCKED WordPress/WooCommerce/Meta). Run: php tests/run.php
 * See tests/README.md for what is and is not proven by these tests.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fake-orderutil.php';

foreach ( array( 'logger', 'settings', 'scheduler', 'template-manager', 'api', 'confirmation-manager', 'order-handler', 'webhook', 'admin-actions' ) as $f ) {
	require ORDERCANON_PATH . 'includes/class-ordercanon-' . $f . '.php';
}
foreach ( array( 'admin-dashboard', 'orders-table' ) as $f ) {
	require ORDERCANON_PATH . 'admin/class-ordercanon-' . $f . '.php';
}
function ordercanon_get_author_uri() { return ''; }

const TOKEN  = 'EAAB_SUPER_SECRET_TOKEN_123';
const SECRET = 'app_secret_value_456';
const PHONE  = '923001234567'; // Normalised from "0300 1234567", PK.

$GLOBALS['oc_t'] = array( 'pass' => 0, 'fail' => 0, 'names' => array() );
function ok( $cond, $msg ) {
	if ( $cond ) { $GLOBALS['oc_t']['pass']++; echo "    ✔ $msg\n"; } else { $GLOBALS['oc_t']['fail']++; echo "    ✖ FAIL: $msg\n"; }
}
function section( $n ) { echo "\n[$n]\n"; }

function setup( array $over = array() ) {
	oc_reset();
	update_option( 'ordercanon_settings', array_merge( OrderCanon_Settings::defaults(), array(
		'enabled' => 'yes', 'phone_number_id' => '555000111', 'waba_id' => '777', 'access_token' => OrderCanon_Settings::encrypt( TOKEN ), 'app_secret' => OrderCanon_Settings::encrypt( SECRET ),
		'verify_token' => 'verify-me', 'details_template' => 'order_details', 'confirm_template' => 'order_confirm', 'template_language' => 'en', 'default_country' => 'PK',
	), $over ) );
	OrderCanon_Order_Handler::init();
}
function new_order( array $p = array() ) { return new WC_Order( $p ); }

/** Place an order as the storefront would, run the queued send with two accepted messages. */
function place_and_send( array $p = array(), $ids = array( 'wamid.D1', 'wamid.C1' ) ) {
	$o = new_order( $p + array( 'status' => 'processing' ) );
	OrderCanon_Order_Handler::on_checkout( $o->id, null, $o );
	if ( 'pending' === $o->get_status() ) { $o->update_status( 'on-hold' ); } // e.g. BACS gateway after checkout.
	foreach ( $ids as $i ) { oc_http_ok( $i ); }
	OrderCanon_Order_Handler::send_request( $o->id );
	return $o;
}
function payloads( $order ) { // YES/NO payloads from the confirmation request that was sent.
	foreach ( array_reverse( $GLOBALS['oc']['http_log'] ) as $req ) {
		foreach ( $req['body']['template']['components'] ?? array() as $c ) {
			if ( 'button' === $c['type'] ) { $b[ $c['index'] ] = $c['parameters'][0]['payload']; }
		}
		if ( ! empty( $b ) ) { return array( 'yes' => $b['0'], 'no' => $b['1'] ); }
	}
	return null;
}
function webhook( $payload_arr, $secret = SECRET, $sig = null ) {
	$body = json_encode( $payload_arr );
	$sig  = null === $sig ? 'sha256=' . hash_hmac( 'sha256', $body, $secret ) : $sig;
	return OrderCanon_Webhook::receive( new WP_REST_Request( $body, array( 'x_hub_signature_256' => $sig ) ) );
}
function tap( $payload, $from = PHONE, $id = null, $context = null ) {
	$msg = array( 'from' => $from, 'id' => $id ?: 'wamid.IN' . uniqid(), 'type' => 'button', 'button' => array( 'payload' => $payload, 'text' => 'YES' ) );
	if ( $context ) { $msg['context'] = array( 'id' => $context ); }
	return array( 'object' => 'whatsapp_business_account', 'entry' => array( array( 'changes' => array( array( 'value' => array( 'metadata' => array( 'phone_number_id' => '555000111' ), 'messages' => array( $msg ) ) ) ) ) ) );
}
function status_hook( $wamid, $status, $code = null ) {
	$st = array( 'id' => $wamid, 'status' => $status );
	if ( $code ) { $st['errors'] = array( array( 'code' => $code, 'title' => 'Message undeliverable' ) ); }
	return array( 'object' => 'whatsapp_business_account', 'entry' => array( array( 'changes' => array( array( 'value' => array( 'metadata' => array( 'phone_number_id' => '555000111' ), 'statuses' => array( $st ) ) ) ) ) ) );
}
$M = 'OrderCanon_Confirmation_Manager';
$H = 'OrderCanon_Order_Handler';
function st( $o ) { return OrderCanon_Confirmation_Manager::get_status( $o ); }
function notes( $o ) { return implode( ' | ', $o->notes ); }

/* ============================================================ 1-3 */
section( '1-3. New eligible order → On hold, Order Pending, send scheduled once' );
setup();
$o = new_order( array( 'status' => 'processing' ) );
$H::on_checkout( $o->id, null, $o );
ok( 'on-hold' === $o->get_status(), 'native status set to On hold' );
ok( 'pending' === st( $o ), 'confirmation state is Order Pending' );
ok( 1 === count( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) ), 'WhatsApp send scheduled' );
$H::on_checkout( $o->id, null, $o ); $H::handle_new_order( $o );
ok( 1 === count( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) ), 'repeated checkout events do not schedule a second send (processed once)' );
$bacs = new_order( array( 'payment_method' => 'bacs', 'status' => 'pending' ) ); $H::on_checkout( $bacs->id, null, $bacs );
ok( 'pending' === $bacs->get_status() && '' === st( $bacs ), 'non-eligible payment method (BACS) is untouched in default COD mode' );
$done = new_order( array( 'status' => 'completed' ) ); $H::handle_new_order( $done );
ok( 'completed' === $done->get_status() && '' === st( $done ), 'order already completed by another workflow is untouched' );
update_option( 'ordercanon_settings', array_merge( get_option( 'ordercanon_settings' ), array( 'enabled' => 'no' ) ) );
$dis = new_order(); $H::handle_new_order( $dis );
ok( 'processing' === $dis->get_status() && '' === st( $dis ), 'automation disabled: orders untouched' );

section( '1b. Gateway sets the status AFTER the checkout hook (real COD sequence)' );
setup();
$g = new_order( array( 'status' => 'pending' ) );
$H::on_checkout( $g->id, null, $g );
ok( 'pending' === $g->get_status() && 'pending' === st( $g ) && ! oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ), 'checkout hook: state Order Pending, nothing sent yet, status left to the gateway' );
$g->update_status( 'processing' ); // COD gateway
ok( 'on-hold' === $g->get_status(), 'after the gateway sets Processing the order is moved to On hold' );
ok( 1 === count( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) ), 'WhatsApp send scheduled exactly once' );
$g->update_status( 'processing' ); $g->update_status( 'on-hold' );
ok( 1 === count( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) ), 'later status changes do not schedule another send' );

/* ============================================================ 4-5 */
section( '4-5. Order details message + confirmation request with YES/NO buttons' );
setup();
$o = place_and_send();
$log = $GLOBALS['oc']['http_log'];
ok( 2 === count( $log ), 'exactly two API calls' );
ok( false !== strpos( $log[0]['url'], '/555000111/messages' ) && 'order_details' === $log[0]['body']['template']['name'], 'message 1 uses the order-details template' );
$vars = array_column( $log[0]['body']['template']['components'][0]['parameters'], 'text' );
ok( 'Ahmed' === $vars[0] && 'Test Store' === $vars[1] && (string) $o->id === $vars[2], 'variables: first name, store, order number' );
ok( false !== strpos( $vars[3], '2 × Product A – Rs. 1,500' ) && false !== strpos( $vars[3], '1 × Product B – Rs. 800' ), 'items with quantity and line price' );
ok( false !== strpos( $vars[4], 'Subtotal: Rs. 2,300' ) && false !== strpos( $vars[4], 'Delivery: Rs. 200' ) && false !== strpos( $vars[4], 'Total: Rs. 2,500' ), 'subtotal, delivery and total (no discount line when zero)' );
ok( 'House 1, Lahore, Pakistan' === $vars[5], 'delivery address flattened' );
ok( 'order_confirm' === $log[1]['body']['template']['name'] && PHONE === $log[1]['body']['to'], 'message 2 uses the confirmation template, to the normalised number' );
$btn = array_values( array_filter( $log[1]['body']['template']['components'], function ( $c ) { return 'button' === $c['type']; } ) );
ok( 2 === count( $btn ) && 'quick_reply' === $btn[0]['sub_type'] && '0' === $btn[0]['index'] && '1' === $btn[1]['index'], 'two quick-reply buttons (index 0 = YES, 1 = NO)' );
$pl = payloads( $o );
ok( $M::parse_payload( $pl['yes'] )[0] === 'confirm' && $M::parse_payload( $pl['no'] )[0] === 'decline' && $M::parse_payload( $pl['yes'] )[1] === $o->id, 'payloads are signed and order-specific' );
ok( strlen( $pl['yes'] ) < 256, 'payload within Meta 256-char limit' );
ok( 'Bearer ' . TOKEN === $log[0]['args']['headers']['Authorization'], 'access token sent only as Authorization header' );
ok( 'pending' === st( $o ) && 'on-hold' === $o->get_status(), 'still Order Pending / On hold awaiting the customer' );
ok( 2 === count( $o->get_meta( OrderCanon_Confirmation_Manager::META_MSGS ) ) && 'accepted' === array_values( $o->get_meta( $M::META_MSGS ) )[0]['status'], 'message IDs tracked; HTTP 200 recorded only as "accepted"' );
ok( oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT ) && oc_scheduled( OrderCanon_Scheduler::ACTION_CHECK ), 'timeout and delivery-check tasks scheduled' );
$n = count( $GLOBALS['oc']['http_log'] ); $H::send_request( $o->id );
ok( $n === count( $GLOBALS['oc']['http_log'] ), 'a second send_request for the same order sends nothing (idempotent)' );

/* ============================================================ 6 YES */
section( '6. Valid YES response (COD)' );
setup(); $o = place_and_send(); $pl = payloads( $o );
oc_http_ok( 'wamid.R1' );
$r = webhook( tap( $pl['yes'], PHONE, 'wamid.IN1', 'wamid.C1' ) );
ok( 200 === $r->status, 'webhook accepted' );
ok( 'confirmed' === st( $o ), 'Order Confirmed' );
ok( 'processing' === $o->get_status(), 'COD order moved to Processing' );
ok( null === $o->get_date_paid() && ! in_array( 'completed', $o->status_log, true ), 'order NOT marked as paid' );
ok( 'whatsapp' === $o->get_meta( $M::META_SOURCE ) && (int) $o->get_meta( $M::META_ANSWER ) > 0, 'source (WhatsApp) and timestamp recorded' );
ok( ! oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT ) && ! oc_scheduled( OrderCanon_Scheduler::ACTION_CHECK ), 'scheduled tasks cleaned up after the decision' );
ok( 3 === count( $GLOBALS['oc']['http_log'] ) && 'text' === $GLOBALS['oc']['http_log'][2]['body']['type'], 'thank-you text reply sent' );

/* ============================================================ 7 NO + 18 stock */
section( '7 & 18. Valid NO response → Cancelled (stock restoration is delegated to WooCommerce)' );
setup(); $o = place_and_send(); $pl = payloads( $o ); oc_http_ok( 'wamid.R2' );
webhook( tap( $pl['no'] ) );
ok( 'declined' === st( $o ) && 'cancelled' === $o->get_status(), 'Order Declined + native status Cancelled' );
ok( 1 === count( array_keys( $o->status_log, 'cancelled', true ) ), 'WooCommerce cancel transition executed exactly once (WC core restores stock on that transition – verify on a real site)' );
ok( 'whatsapp' === $o->get_meta( $M::META_SOURCE ) && (int) $o->get_meta( $M::META_ANSWER ) > 0, 'source and decline timestamp recorded' );

/* ============================================================ 8 recipient unavailable */
section( '8. Recipient unavailable (Graph 131026) → Couldn\'t Reach, order stays On hold' );
setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o );
oc_http_error( 400, 131026, 'Message undeliverable' ); $H::send_request( $o->id );
ok( 'unreachable' === st( $o ), 'Couldn\'t Reach on WhatsApp' );
ok( 'on-hold' === $o->get_status(), 'native status remains On hold' );
ok( 1 === count( $GLOBALS['oc']['http_log'] ), 'no further messages attempted' );
ok( 0 === $GLOBALS['oc']['mail'] && 1 === count( $GLOBALS['oc']['http_log'] ), 'no admin e-mail and no admin WhatsApp message' );
ok( ! oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) || count( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ) ) === 1, 'no retry scheduled (only the original queue entry may exist)' );
// Async delivery failure (webhook) variant.
setup(); $o = place_and_send();
webhook( status_hook( 'wamid.D1', 'failed', 131026 ) );
ok( 'unreachable' === st( $o ) && 'on-hold' === $o->get_status(), 'async failed receipt 131026 with nothing delivered → Couldn\'t Reach' );
$GLOBALS['oc']['http_log'] = array();
webhook( status_hook( 'wamid.D1', 'failed', 131026 ) );
ok( 'unreachable' === st( $o ) && 1 === count( array_filter( $o->notes, function ( $n ) { return false !== strpos( $n, "couldn't reach" ); } ) ), 'redelivered failed receipt is idempotent (one note)' );
setup(); $o = place_and_send();
webhook( status_hook( 'wamid.D1', 'delivered' ) ); webhook( status_hook( 'wamid.C1', 'failed', 131026 ) );
ok( 'pending' === st( $o ), 'a failure after another message was delivered does NOT mark unreachable' );
setup(); $o = place_and_send();
webhook( status_hook( 'wamid.D1', 'failed', 131049 ) );
ok( 'pending' === st( $o ), 'ambiguous code 131049 (Meta chose not to deliver) is NOT treated as unreachable' );
$o2 = place_and_send( array(), array( 'wamid.D11', 'wamid.C11' ) ); webhook( status_hook( 'wamid.D11', 'read' ) ); webhook( status_hook( 'wamid.D11', 'delivered' ) );
ok( 'read' === $o2->get_meta( $M::META_MSGS )['wamid.D11']['status'], 'delivery status never moves backwards' );
ok( 200 === webhook( status_hook( 'wamid.UNKNOWN', 'delivered' ) )->status, 'status for an unknown message ID is ignored safely' );
// Confirmation request (message 2) rejected as recipient error after message 1 accepted → NOT unreachable.
setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o );
oc_http_ok( 'wamid.D9' ); oc_http_error( 400, 131026, 'Message undeliverable' ); $H::send_request( $o->id );
ok( 'pending' === st( $o ) && 'on-hold' === $o->get_status(), 'details accepted but confirmation request failed → stays Pending (handled separately)' );
oc_http_ok( 'wamid.C9' ); $before = count( $GLOBALS['oc']['http_log'] ); $H::send_request( $o->id );
$replayed = array_slice( $GLOBALS['oc']['http_log'], $before );
ok( 1 === count( $replayed ) && 'order_confirm' === $replayed[0]['body']['template']['name'], 'retry re-sends ONLY the confirmation request (details not duplicated)' );
$no_phone = new_order( array( 'phone' => '' ) ); $H::on_checkout( $no_phone->id, null, $no_phone ); $H::send_request( $no_phone->id );
ok( 'unreachable' === st( $no_phone ), 'order without a valid phone number → Couldn\'t Reach' );

/* ============================================================ 9 temporary failure */
section( '9. Temporary API failures keep Pending / On hold and retry' );
foreach ( array( 'timeout' => function () { oc_http_timeout(); }, '503' => function () { oc_http_error( 503, 0, 'Service unavailable' ); }, 'rate limit' => function () { oc_http_error( 429, 130429, 'Rate limit hit', array( 'retry-after' => '120' ) ); } ) as $label => $q ) {
	setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o ); $q(); $H::send_request( $o->id );
	ok( 'pending' === st( $o ) && 'on-hold' === $o->get_status(), "$label: Pending + On hold" );
	$retries = array_filter( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ), function ( $s ) { return $s['when'] > 0; } );
	ok( 1 === count( $retries ), "$label: retry scheduled" );
	if ( 'rate limit' === $label ) { ok( reset( $retries )['when'] - time() >= 118, 'rate limit: honours Retry-After' ); }
}
$GLOBALS['oc']['scheduled'] = array();
for ( $i = 0; $i < 4; $i++ ) { oc_http_timeout(); $H::send_request( $o->id, false ); }
ok( count( array_filter( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ), function ( $s ) { return $s['when'] > 0; } ) ) <= 2, 'retries are capped' );

/* ============================================================ 10 auth failure */
section( '10. Authentication failure is NOT "unreachable" and is not retried' );
setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o );
oc_http_error( 401, 190, 'Error validating access token: Session has expired' ); $H::send_request( $o->id );
ok( 'pending' === st( $o ) && 'on-hold' === $o->get_status(), 'stays Order Pending / On hold' );
ok( false !== strpos( notes( $o ), 'authentication failure' ), 'order note names the cause' );
ok( 0 === count( array_filter( oc_scheduled( OrderCanon_Scheduler::ACTION_SEND ), function ( $s ) { return $s['when'] > 0; } ) ), 'no automatic retry for authentication errors' );
$s = OrderCanon_Logger::get_api_status(); ok( empty( $s['ok'] ), 'API status shows the failure' );
ok( 'auth' === OrderCanon_Logger::get_errors()[0]['category'], 'recorded in Recent API errors' );
foreach ( array( array( 'credentials', 404, 100, 33 ), array( 'template', 404, 132001, 0 ), array( 'other', 400, 131009, 0 ) ) as $c ) {
	$e = new WP_Error( 'ordercanon_api', 'x', array( 'code' => $c[2], 'http' => $c[1], 'subcode' => $c[3] ) );
	ok( $c[0] === OrderCanon_API::classify( $e ), "classified as {$c[0]}" );
}

/* ============================================================ 11 duplicate webhook */
section( '11. Duplicate / delayed webhooks cannot overwrite a final decision' );
setup(); $o = place_and_send(); $pl = payloads( $o ); oc_http_ok( 'wamid.R3' );
webhook( tap( $pl['yes'], PHONE, 'wamid.DUP' ) ); $calls = count( $GLOBALS['oc']['http_log'] ); $log_n = count( $o->notes );
webhook( tap( $pl['yes'], PHONE, 'wamid.DUP' ) );
ok( $calls === count( $GLOBALS['oc']['http_log'] ) && $log_n === count( $o->notes ), 'identical redelivery (same message ID) is ignored: no second reply, no second note' );
oc_http_ok( 'wamid.R4' ); webhook( tap( $pl['no'], PHONE, 'wamid.LATE' ) );
ok( 'confirmed' === st( $o ) && 'processing' === $o->get_status(), 'a later NO cannot change the confirmed order' );
ok( 1 === count( array_keys( $o->status_log, 'processing', true ) ), 'status transition applied only once' );

/* ============================================================ 12 signature + forgery */
section( '12. Invalid signature and forged / mismatched replies' );
setup(); $o = place_and_send(); $pl = payloads( $o );
ok( 403 === webhook( tap( $pl['yes'] ), SECRET, 'sha256=deadbeef' )->status, 'wrong signature → 403' );
ok( 403 === webhook( tap( $pl['yes'] ), 'other-secret' )->status, 'signed with the wrong secret → 403' );
ok( 403 === webhook( tap( $pl['yes'] ), SECRET, '' )->status, 'missing signature → 403' );
ok( 'pending' === st( $o ), 'state unchanged by rejected calls' );
ok( 400 === webhook( array( 'object' => 'whatsapp_business_account' ) )->status && 400 === OrderCanon_Webhook::receive( new WP_REST_Request( 'not json', array( 'x_hub_signature_256' => 'sha256=' . hash_hmac( 'sha256', 'not json', SECRET ) ) ) )->status, 'malformed payload → 400' );
$s = get_option( 'ordercanon_settings' ); $s['app_secret'] = ''; update_option( 'ordercanon_settings', $s );
ok( 403 === webhook( tap( $pl['yes'] ) )->status, 'no App Secret configured → webhooks rejected' );
setup(); $o = place_and_send(); $pl = payloads( $o ); $other = place_and_send( array( 'phone' => '0311 7654321' ), array( 'wamid.D2', 'wamid.C2' ) );
webhook( tap( str_replace( '|' . $o->id . '|', '|' . $other->id . '|', $pl['yes'] ) ) );
ok( 'pending' === st( $other ) && 'pending' === st( $o ), 'payload altered to another order ID → rejected' );
webhook( tap( $pl['yes'], '923331112222' ) );
ok( 'pending' === st( $o ), 'reply from a different phone number → rejected' );
webhook( tap( $pl['yes'], PHONE, null, 'wamid.NOT_OURS' ) );
ok( 'pending' === st( $o ), 'reply quoting a message that is not this order\'s confirmation → rejected' );
webhook( tap( 'oc2|confirm|' . $o->id . '|AAAAAAAAAAAAAAAAAAAA|0000000000000000' ) );
ok( 'pending' === st( $o ), 'forged payload (bad signature) → rejected' );
// verification handshake
$GLOBALS['oc']['filters']['ordercanon_exit_after_challenge'] = false;
ok( '1158201444' === OrderCanon_Webhook::verify( new WP_REST_Request( '', array(), array( 'hub.mode' => 'subscribe', 'hub.verify_token' => 'verify-me', 'hub.challenge' => '1158201444' ) ) ), 'GET verification returns the challenge with the right token' );
ok( 403 === OrderCanon_Webhook::verify( new WP_REST_Request( '', array(), array( 'hub.mode' => 'subscribe', 'hub.verify_token' => 'nope', 'hub.challenge' => '1' ) ) )->status, 'GET verification refused with a wrong token' );

/* ============================================================ 13 expired / replaced */
section( '13. Expired or superseded confirmation requests' );
setup(); $o = place_and_send(); $pl = payloads( $o );
$o->update_meta_data( $M::META_EXPIRES, time() - 5 ); webhook( tap( $pl['yes'] ) );
ok( 'pending' === st( $o ) && 'on-hold' === $o->get_status(), 'expired buttons cannot change the order' );
setup(); $o = place_and_send(); $old = payloads( $o );
oc_http_ok( 'wamid.D3' ); oc_http_ok( 'wamid.C3' ); $H::send_request( $o->id, true );
webhook( tap( $old['yes'] ) );
ok( 'pending' === st( $o ), 'buttons from before a resend are invalid' );
$new = payloads( $o ); oc_http_ok( 'wamid.R9' ); webhook( tap( $new['yes'], PHONE, null, 'wamid.C3' ) );
ok( 'confirmed' === st( $o ), 'buttons from the latest request work' );
$closed = place_and_send( array(), array( 'wamid.D5', 'wamid.C5' ) ); $cp = payloads( $closed ); $closed->update_status( 'cancelled' ); oc_http_ok( 'wamid.R8' );
webhook( tap( $cp['yes'] ) );
ok( 'pending' === st( $closed ) && 'cancelled' === $closed->get_status(), 'already-cancelled order cannot be confirmed by a late YES' );
$closed2 = place_and_send( array(), array( 'wamid.D6', 'wamid.C6' ) ); $closed2->status = 'refunded';
ok( is_wp_error( $M::decide( $closed2->id, 'confirmed', 'admin', array( 'pending' ) ) ), 'refunded order cannot be decided' );
ok( is_wp_error( $M::decide( 999999, 'confirmed', 'whatsapp', array( 'pending' ) ) ), 'deleted / unknown order handled without a fatal' );

/* ============================================================ 14-15 admin */
section( '14-15. Administrator manual Confirm / Decline (unreachable orders only)' );
$A = 'OrderCanon_Admin_Actions';
setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o ); oc_http_error( 400, 131026, 'undeliverable' ); $H::send_request( $o->id );
ok( 'unreachable' === st( $o ) && 'on-hold' === $o->get_status(), 'precondition: unreachable + On hold' );
$r = $A::apply( $o->id, 'confirm' );
ok( true === $r && 'confirmed' === st( $o ) && 'processing' === $o->get_status(), 'admin Confirm → Order Confirmed + Processing (COD)' );
ok( 'admin' === $o->get_meta( $M::META_SOURCE ) && 'shopmanager' === $o->get_meta( $M::META_ACTOR ) && (int) $o->get_meta( $M::META_ANSWER ) > 0, 'source Admin + timestamp recorded' );
setup(); $o = new_order( array( 'status' => 'processing' ) ); $H::on_checkout( $o->id, null, $o ); oc_http_error( 400, 131026, 'undeliverable' ); $H::send_request( $o->id );
ok( true === $A::apply( $o->id, 'decline' ) && 'declined' === st( $o ) && 'cancelled' === $o->get_status(), 'admin Decline → Order Declined + Cancelled' );
ok( is_wp_error( $A::apply( $o->id, 'confirm' ) ), 'a decided order cannot be re-decided' );
setup(); $o = place_and_send();
ok( is_wp_error( $A::apply( $o->id, 'confirm' ) ) && 'pending' === st( $o ), 'Confirm refused for a Pending order (not unreachable)' );
ok( is_wp_error( $A::apply( 424242, 'confirm' ) ) && is_wp_error( $A::apply( $o->id, 'reset' ) ), 'unknown order / unknown action refused' );
$_GET = array( 'order_id' => $o->id, 'do' => 'confirm' );
$GLOBALS['oc']['nonce_ok'] = false; $blocked = false; try { $A::handle_single(); } catch ( WP_Die $e ) { $blocked = true; }
ok( $blocked, 'bad nonce → request refused' );
$GLOBALS['oc']['nonce_ok'] = true; $GLOBALS['oc']['user_caps'] = array(); $blocked = false; try { $A::handle_single(); } catch ( WP_Die $e ) { $blocked = true; }
ok( $blocked && 'pending' === st( $o ), 'user without capability → refused' );
$GLOBALS['oc']['user_caps'] = array( 'edit_shop_orders' => true ); $_GET['do'] = 'explode'; $blocked = false; try { $A::handle_single(); } catch ( WP_Die $e ) { $blocked = true; }
ok( $blocked, 'invalid action name → refused' );
$_GET = array();

/* ============================================================ 16 timeout */
section( '16. No-response timeout' );
setup(); $o = place_and_send();
$H::on_timeout( $o->id );
ok( (int) $o->get_meta( $M::META_TIMEOUT ) > 0 && 'pending' === st( $o ) && 'on-hold' === $o->get_status(), 'flagged "no response" but still Pending / On hold (not confirmed, not cancelled)' );
ok( 0 === $GLOBALS['oc']['mail'], 'no notification sent' );
ok( 1 === count( oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT ) ), 'timeout task was scheduled at send time' );
$t = oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT )[0]['when'] - time(); ok( abs( $t - 86400 ) < 5, 'default timeout is 24 hours' );
setup( array( 'timeout_preset' => 'custom', 'timeout_custom' => 45 ) ); $o2 = place_and_send(); $t = oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT )[0]['when'] - time(); ok( abs( $t - 2700 ) < 5, 'custom timeout (45 min) honoured' );
setup(); $o = place_and_send(); $pl = payloads( $o ); oc_http_ok( 'wamid.R6' ); webhook( tap( $pl['yes'] ) ); $H::on_timeout( $o->id );
ok( 'confirmed' === st( $o ) && ! $o->get_meta( $M::META_TIMEOUT ), 'timeout after a decision does nothing' );
setup(); $o = place_and_send(); $o->update_status( 'cancelled' );
ok( ! oc_scheduled( OrderCanon_Scheduler::ACTION_TIMEOUT ), 'cancelling the order elsewhere removes the scheduled tasks' );

/* ============================================================ 17 prepaid */
section( '17. Prepaid orders never get marked paid by a customer confirmation' );
setup( array( 'cod_only' => 'no', 'payment_methods' => array( 'cod', 'bacs' ) ) );
$unpaid = place_and_send( array( 'payment_method' => 'bacs', 'status' => 'pending' ) ); $pl = payloads( $unpaid ); oc_http_ok( 'wamid.R7' );
ok( 'pending' === st( $unpaid ) && 'on-hold' === $unpaid->get_status(), 'prepaid order enters the flow when its method is enabled' );
webhook( tap( $pl['yes'] ) );
ok( 'confirmed' === st( $unpaid ) && 'on-hold' === $unpaid->get_status() && null === $unpaid->get_date_paid(), 'unpaid prepaid order: Confirmed but stays On hold and unpaid' );
ok( false !== strpos( notes( $unpaid ), 'payment has not been received' ), 'note explains it is waiting for payment' );
$paid = place_and_send( array( 'payment_method' => 'bacs', 'status' => 'pending', 'date_paid' => '2026-12-11' ), array( 'wamid.D8', 'wamid.C8' ) ); $pl2 = payloads( $paid ); oc_http_ok( 'wamid.R10' );
webhook( tap( $pl2['yes'] ) );
ok( 'processing' === $paid->get_status() && '2026-12-11' === $paid->get_date_paid(), 'paid prepaid order released to Processing; payment data untouched' );
$bacs = new_order( array( 'payment_method' => 'bacs', 'status' => 'pending' ) ); setup(); $H::handle_new_order( $bacs );
ok( '' === st( $bacs ), 'COD-only mode (default) ignores prepaid orders' );

/* ============================================================ 19-20 hooks */
section( '19-20. HPOS and legacy storage wiring (static checks only – see tests/README.md)' );
setup(); OrderCanon_Orders_Table::init(); $h = $GLOBALS['oc']['hooks'];
foreach ( array( 'manage_woocommerce_page_wc-orders_columns', 'manage_woocommerce_page_wc-orders_custom_column', 'woocommerce_order_list_table_restrict_manage_orders', 'woocommerce_order_list_table_prepare_items_query_args', 'bulk_actions-woocommerce_page_wc-orders' ) as $hook ) { ok( ! empty( $h[ $hook ] ), "HPOS hook registered: $hook" ); }
foreach ( array( 'manage_edit-shop_order_columns', 'manage_shop_order_posts_custom_column', 'restrict_manage_posts', 'pre_get_posts', 'bulk_actions-edit-shop_order' ) as $hook ) { ok( ! empty( $h[ $hook ] ), "legacy hook registered: $hook" ); }
$_GET['oc_status'] = 'unreachable'; $args = OrderCanon_Orders_Table::hpos_filter_query( array() );
ok( 'unreachable' === $args['meta_query'][0]['value'] && '_ordercanon_status' === $args['meta_query'][0]['key'], 'HPOS filter adds a meta_query on the confirmation state' );
$_GET['oc_status'] = 'overdue'; $args = OrderCanon_Orders_Table::hpos_filter_query( array() ); ok( 'AND' === $args['meta_query'][0]['relation'], 'overdue (no response) filter builds a compound meta query' );
$_GET = array(); ok( array() === OrderCanon_Orders_Table::hpos_filter_query( array() ), 'no filter → query untouched' );
$GLOBALS['oc']['hpos'] = true; ok( false !== strpos( OrderCanon_Orders_Table::list_url( 'pending' ), 'page=wc-orders&oc_status=pending' ), 'dashboard link targets the HPOS orders page' );
$GLOBALS['oc']['hpos'] = false; ok( false !== strpos( OrderCanon_Orders_Table::list_url( 'pending' ), 'edit.php?post_type=shop_order&oc_status=pending' ), 'dashboard link targets the legacy orders list' );
$badges = array(); foreach ( array_keys( $M::statuses() ) as $s ) { $badges[] = OrderCanon_Orders_Table::badge( $s ); }
ok( 4 === count( array_unique( $badges ) ) && false !== strpos( htmlspecialchars_decode( implode( '', $badges ), ENT_QUOTES ), "Couldn't Reach on WhatsApp" ), 'four distinct badges incl. "Couldn\'t Reach on WhatsApp"' );
setup(); $a = place_and_send(); $b = place_and_send( array(), array( 'wamid.D7', 'wamid.C7' ) ); $b->update_meta_data( $M::META_STATUS, 'declined' );
ok( 1 === OrderCanon_Admin_Dashboard::count( 'pending' ) && 1 === OrderCanon_Admin_Dashboard::count( 'declined' ), 'dashboard counters count each state' );

/* ============================================================ Security hygiene */
section( 'Security hygiene' );
$all_logs = json_encode( $GLOBALS['oc']['wc_log'] ) . json_encode( get_option( 'ordercanon_recent_errors' ) ) . json_encode( get_option( 'ordercanon_recent_events' ) );
setup( array( 'debug' => 'yes' ) ); $o = place_and_send(); OrderCanon_Logger::log( 'leak test ' . TOKEN . ' and ' . SECRET, 'error' );
$all_logs .= json_encode( $GLOBALS['oc']['wc_log'] ) . json_encode( get_option( 'ordercanon_recent_events' ) );
ok( false === strpos( $all_logs, TOKEN ) && false === strpos( $all_logs, SECRET ), 'access token and app secret never appear in logs or diagnostics' );
$stored = json_encode( get_option( 'ordercanon_settings' ) );
ok( false === strpos( $stored, TOKEN ) && false === strpos( $stored, SECRET ) && false !== strpos( $stored, 'enc1:' ), 'credentials stored encrypted, not in clear text' );
ok( false === strpos( json_encode( get_option( 'ordercanon_recent_events' ) ), PHONE ), 'diagnostics keep no customer phone numbers' );
ok( OrderCanon_Settings::get( 'access_token' ) === TOKEN, 'credentials decrypt correctly for API use' );

echo "\n==============================\n";
printf( "Passed: %d   Failed: %d\n", $GLOBALS['oc_t']['pass'], $GLOBALS['oc_t']['fail'] );
exit( $GLOBALS['oc_t']['fail'] ? 1 : 0 );
