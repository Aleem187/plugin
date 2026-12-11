<?php
/**
 * Minimal in-memory fakes of the WordPress / WooCommerce APIs OrderCanon uses.
 *
 * IMPORTANT: this is a MOCKED environment. It verifies OrderCanon's own logic. It cannot prove real
 * WooCommerce behaviour (HPOS tables, stock restoration, emails) or real WhatsApp delivery.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ORDERCANON_VERSION', 'test' );
define( 'ORDERCANON_FILE', dirname( __DIR__ ) . '/ordercanon/ordercanon.php' );
define( 'ORDERCANON_PATH', dirname( __DIR__ ) . '/ordercanon/' );
define( 'ORDERCANON_URL', 'http://example.test/wp-content/plugins/ordercanon/' );

class WooCommerce {}

/* ---------------------------------------------------------------- WP core */
class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_REST_Request {
	public $body; public $headers = array(); public $params = array();
	public function __construct( $body = '', $headers = array(), $params = array() ) { $this->body = $body; $this->headers = $headers; $this->params = $params; }
	public function get_body() { return $this->body; }
	public function get_header( $k ) { return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null; }
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
}
class WP_REST_Response {
	public $data; public $status;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
}
class WP_Die extends Exception {}
class Redirect extends Exception {}

function is_wp_error( $t ) { return $t instanceof WP_Error; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_attr__( $s ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function esc_url_raw( $s ) { return (string) $s; }
function esc_js( $s ) { return addslashes( (string) $s ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $s ) ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_specialchars_decode( $s ) { return htmlspecialchars_decode( (string) $s ); }
function wp_json_encode( $d ) { return json_encode( $d ); }
function wp_parse_args( $a, $b ) { return array_merge( $b, (array) $a ); }
function wp_salt( $s = '' ) { return 'test-salt-' . $s; }
function wp_generate_password( $len = 12 ) { return substr( bin2hex( random_bytes( $len ) ), 0, $len ); }
function wp_list_pluck( $l, $k ) { return array_column( $l, $k ); }
function number_format_i18n( $n ) { return number_format( $n ); }
function get_bloginfo( $k ) { return 'Test Store'; }
function wp_date( $f, $t ) { return date( $f, $t ); }
function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }
function rest_url( $p = '' ) { return 'http://example.test/wp-json/' . $p; }
function plugin_basename( $f ) { return basename( $f ); }
function add_query_arg( $a, $b = '', $c = '' ) { if ( is_array( $a ) ) { $u = $b; } else { $u = $c; $a = array( $a => $b ); } return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( $a ); }
function wp_nonce_url( $u, $a ) { return $u . '&_wpnonce=' . md5( $a ); }
function checked( $a, $b = true, $e = true ) { return $a == $b ? 'checked' : ''; }
function selected( $a, $b = true, $e = true ) { return $a == $b ? 'selected' : ''; }
function __return_true() { return true; }

$GLOBALS['oc'] = array();
function oc_reset() {
	$GLOBALS['oc'] = array( 'options' => array(), 'hooks' => array(), 'orders' => array(), 'scheduled' => array(), 'http_queue' => array(), 'http_log' => array(), 'wc_log' => array(), 'mail' => 0, 'user_caps' => array( 'edit_shop_orders' => true, 'manage_woocommerce' => true ), 'nonce_ok' => true, 'next_id' => 1000, 'hpos' => false, 'filters' => array() );
}
oc_reset();

/* Options */
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['oc']['options'] ) ? $GLOBALS['oc']['options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['oc']['options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $d = '', $a = 'yes' ) { if ( array_key_exists( $k, $GLOBALS['oc']['options'] ) ) { return false; } $GLOBALS['oc']['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['oc']['options'][ $k ] ); return true; }

/* Hooks */
function add_action( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['oc']['hooks'][ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['oc']['hooks'][ $h ][] = $cb; return true; }
function do_action( $h, ...$args ) { foreach ( $GLOBALS['oc']['hooks'][ $h ] ?? array() as $cb ) { if ( is_callable( $cb ) ) { call_user_func_array( $cb, $args ); } } }
function apply_filters( $h, $v, ...$args ) { if ( isset( $GLOBALS['oc']['filters'][ $h ] ) ) { return $GLOBALS['oc']['filters'][ $h ]; } return $v; }
function register_activation_hook() {}

/* Scheduling (Action Scheduler + cron) */
function as_enqueue_async_action( $hook, $args = array(), $group = '', $unique = false ) {
	foreach ( $GLOBALS['oc']['scheduled'] as $s ) { if ( $unique && $s['hook'] === $hook && $s['args'] === $args ) { return 0; } }
	$GLOBALS['oc']['scheduled'][] = array( 'hook' => $hook, 'args' => $args, 'when' => 0 ); return 1;
}
function as_schedule_single_action( $when, $hook, $args = array(), $group = '' ) { $GLOBALS['oc']['scheduled'][] = array( 'hook' => $hook, 'args' => $args, 'when' => $when ); return 1; }
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	$GLOBALS['oc']['scheduled'] = array_values( array_filter( $GLOBALS['oc']['scheduled'], function ( $s ) use ( $hook, $args ) { return ! ( $s['hook'] === $hook && $s['args'] === $args ); } ) );
}
function wp_clear_scheduled_hook() {}
function oc_scheduled( $hook = null ) { return array_values( array_filter( $GLOBALS['oc']['scheduled'], function ( $s ) use ( $hook ) { return ! $hook || $s['hook'] === $hook; } ) ); }

/* HTTP (mock Meta Graph API) */
function wp_remote_post( $url, $args = array() ) { return oc_http( 'POST', $url, $args ); }
function wp_remote_get( $url, $args = array() ) { return oc_http( 'GET', $url, $args ); }
function oc_http( $method, $url, $args ) {
	$GLOBALS['oc']['http_log'][] = array( 'method' => $method, 'url' => $url, 'args' => $args, 'body' => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null );
	$next = array_shift( $GLOBALS['oc']['http_queue'] );
	if ( null === $next ) { return array( 'response' => array( 'code' => 599 ), 'body' => '{"error":{"message":"UNEXPECTED REQUEST (test queue empty)","code":0}}', 'headers' => array() ); }
	if ( $next instanceof WP_Error ) { return $next; }
	return array( 'response' => array( 'code' => $next['code'] ), 'body' => json_encode( $next['body'] ), 'headers' => $next['headers'] ?? array() );
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ strtolower( $h ) ] ?? ''; }
/** Queue helpers */
function oc_http_ok( $wamid ) { $GLOBALS['oc']['http_queue'][] = array( 'code' => 200, 'body' => array( 'messages' => array( array( 'id' => $wamid ) ) ) ); }
function oc_http_error( $http, $code, $msg, $headers = array() ) { $GLOBALS['oc']['http_queue'][] = array( 'code' => $http, 'body' => array( 'error' => array( 'message' => $msg, 'code' => $code ) ), 'headers' => $headers ); }
function oc_http_timeout() { $GLOBALS['oc']['http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ); }

/* Users / nonces / redirects */
function current_user_can( $c ) { return ! empty( $GLOBALS['oc']['user_caps'][ $c ] ); }
function wp_get_current_user() { return (object) array( 'user_login' => 'shopmanager' ); }
function get_current_user_id() { return 1; }
function check_admin_referer( $a ) { if ( ! $GLOBALS['oc']['nonce_ok'] ) { throw new WP_Die( 'bad nonce' ); } return true; }
function wp_die( $m = '' ) { throw new WP_Die( (string) $m ); }
function wp_get_referer() { return 'http://example.test/wp-admin/admin.php?page=wc-orders'; }
function wp_safe_redirect( $u ) { throw new Redirect( $u ); }
function remove_query_arg( $k, $u ) { return $u; }
function wp_mail() { $GLOBALS['oc']['mail']++; }

/* ------------------------------------------------------------- WooCommerce */
class WC_Order_Refund {}
class WC_Order_Item_Product {
	public $name; public $qty; public $line;
	public function __construct( $n, $q, $l ) { $this->name = $n; $this->qty = $q; $this->line = $l; }
	public function get_name() { return $this->name; }
	public function get_quantity() { return $this->qty; }
}
class WC_Order {
	public $id; public $status = 'processing'; public $props = array(); public $meta = array(); public $multi = array(); public $notes = array(); public $items = array(); public $status_log = array();
	public function __construct( $props = array() ) {
		$this->id = $GLOBALS['oc']['next_id']++;
		$this->props = array_merge( array( 'payment_method' => 'cod', 'payment_title' => 'Cash on delivery', 'first' => 'Ahmed', 'last' => 'Khan', 'phone' => '0300 1234567', 'country' => 'PK', 'total' => 2500, 'subtotal' => 2300, 'shipping' => 200, 'discount' => 0, 'date_paid' => null, 'address' => 'House 1, Lahore<br/>Pakistan' ), $props );
		if ( isset( $props['status'] ) ) { $this->status = $props['status']; }
		$this->items = array( new WC_Order_Item_Product( 'Product A', 2, 1500 ), new WC_Order_Item_Product( 'Product B', 1, 800 ) );
		$GLOBALS['oc']['orders'][ $this->id ] = $this;
	}
	public function get_id() { return $this->id; }
	public function get_status() { return $this->status; }
	public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
	public function update_status( $new, $note = '' ) {
		$old = $this->status; $this->status = $new; $this->status_log[] = $new; if ( $note ) { $this->notes[] = $note; }
		do_action( 'woocommerce_order_status_changed', $this->id, $old, $new, $this );
	}
	public function get_meta( $k, $single = true ) { if ( isset( $this->meta[ $k ] ) ) { return $this->meta[ $k ]; } return isset( $this->multi[ $k ] ) ? $this->multi[ $k ][0] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function add_meta_data( $k, $v ) { $this->multi[ $k ][] = $v; }
	public function delete_meta_data( $k ) { unset( $this->meta[ $k ], $this->multi[ $k ] ); }
	public function save() { return $this->id; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function get_order_number() { return (string) $this->id; }
	public function get_payment_method() { return $this->props['payment_method']; }
	public function get_payment_method_title() { return $this->props['payment_title']; }
	public function get_billing_first_name() { return $this->props['first']; }
	public function get_billing_last_name() { return $this->props['last']; }
	public function get_billing_phone() { return $this->props['phone']; }
	public function get_billing_country() { return $this->props['country']; }
	public function get_shipping_phone() { return ''; }
	public function get_shipping_country() { return ''; }
	public function get_formatted_shipping_address() { return $this->props['address']; }
	public function get_formatted_billing_address() { return $this->props['address']; }
	public function get_formatted_order_total() { return wc_price( $this->props['total'] ); }
	public function get_items() { return $this->items; }
	public function get_line_total( $item ) { return $item->line; }
	public function get_subtotal() { return $this->props['subtotal']; }
	public function get_total() { return $this->props['total']; }
	public function get_shipping_total() { return $this->props['shipping']; }
	public function get_shipping_tax() { return 0; }
	public function get_total_discount() { return $this->props['discount']; }
	public function get_date_paid() { return $this->props['date_paid']; }
	public function get_date_created() { return null; }
	public function get_currency() { return 'PKR'; }
	public function get_edit_order_url() { return 'http://example.test/order/' . $this->id; }
}
function WC() { return new class { public $countries; public function __construct() { $this->countries = new class { public function get_country_calling_code( $c ) { return array( 'PK' => '+92' )[ $c ] ?? ''; } }; } public function payment_gateways() { return new class { public function payment_gateways() { return array(); } }; } }; }
function wc_price( $a, $args = array() ) { return '<span class="amount">Rs.&nbsp;' . number_format( $a ) . '</span>'; }
function wc_format_datetime() { return ''; }
function wc_get_order( $id ) { return $GLOBALS['oc']['orders'][ (int) $id ] ?? false; }
function wc_get_order_statuses() { return array( 'wc-pending' => 'Pending payment', 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled' ); }
function wc_get_orders( $args ) {
	$out = array();
	foreach ( $GLOBALS['oc']['orders'] as $o ) {
		if ( isset( $args['meta_key'] ) ) {
			$vals = array_merge( isset( $o->meta[ $args['meta_key'] ] ) ? array( $o->meta[ $args['meta_key'] ] ) : array(), $o->multi[ $args['meta_key'] ] ?? array() );
			if ( ! in_array( $args['meta_value'], $vals, true ) ) { continue; }
		}
		$out[] = $o;
	}
	if ( ! empty( $args['paginate'] ) ) { return (object) array( 'total' => count( $out ), 'orders' => $out ); }
	return $out;
}
function wc_get_logger() { return new class { public function log( $l, $m, $c = array() ) { $GLOBALS['oc']['wc_log'][] = array( $l, $m ); } }; }
