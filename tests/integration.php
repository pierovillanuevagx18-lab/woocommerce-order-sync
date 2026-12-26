<?php
/**
 * Runs inside a real WordPress with WooCommerce: wp eval-file tests/integration.php
 *
 * Only the external API is simulated. It writes to the database, so use a test site.
 */

use OrderSync\Settings;
use OrderSync\Sync;

add_filter( 'pre_wp_mail', '__return_true' ); // Nobody receives test emails.

$sent    = array();
$answers = array();
$failed  = 0;

add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) use ( &$sent, &$answers ) {
		if ( 'https://api.example.com/orders' !== $url ) {
			return $response;
		}
		$sent[] = $args;
		$answer = array_shift( $answers ) ?? 201;
		return is_int( $answer )
			? array(
				'response' => array( 'code' => $answer ),
				'body'     => '',
				'headers'  => array(),
				'cookies'  => array(),
			)
			: $answer;
	},
	10,
	3
);

$check = static function ( string $name, bool $ok ) use ( &$failed ): void {
	$failed += $ok ? 0 : 1;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
};

update_option( Settings::URL, 'https://api.example.com/orders' );
update_option( Settings::SECRET, 'test-secret' );

$product = new WC_Product_Simple();
$product->set_name( 'Mug' );
$product->set_sku( 'MUG-' . wp_rand() );
$product->set_regular_price( '64.95' );
$product->save();

$new_order = static function () use ( $product ): WC_Order {
	$order = wc_create_order();
	$order->add_product( $product, 2 );
	$order->set_billing_email( 'ana@example.com' );
	$order->calculate_totals();
	$order->save();
	return $order;
};
$pending   = static fn ( WC_Order $order ): array => array_values(
	as_get_scheduled_actions(
		array(
			'hook'   => Sync::ACTION,
			'status' => ActionScheduler_Store::STATUS_PENDING,
			'search' => '[' . $order->get_id() . ',',
		)
	)
);
$run       = static function ( WC_Order $order ) use ( $pending ): void {
	$action = $pending( $order )[0];
	as_unschedule_action( Sync::ACTION, $action->get_args(), Sync::GROUP );
	do_action_ref_array( Sync::ACTION, $action->get_args() );
};
$is_sent   = static fn ( WC_Order $order ): bool => '' !== wc_get_order( $order->get_id() )->get_meta( Sync::DONE );

// A paid order.
$order = $new_order();
$order->payment_complete();
$check( 'checkout only adds the order to the queue', array() === $sent && 1 === count( $pending( $order ) ) );
$run( $order );
$check( 'the order is sent once and marked', 1 === count( $sent ) && $is_sent( $order ) );
$body = json_decode( $sent[0]['body'], true );
$check( 'the total travels as exact text', '129.90' === $body['total'] );
$check( 'items keep their sku and quantity', $product->get_sku() === $body['items'][0]['sku'] && 2 === $body['items'][0]['quantity'] );
$check( 'no customer data leaves the shop', ! str_contains( $sent[0]['body'], 'ana@example.com' ) );
$headers  = $sent[0]['headers'];
$expected = hash_hmac( 'sha256', $headers['X-Timestamp'] . '.' . $sent[0]['body'], 'test-secret' );
$check( 'the signature is valid', hash_equals( $expected, $headers['X-Signature'] ) );
wc_get_order( $order->get_id() )->update_status( 'completed' );
$check( 'later status changes do not send it again', array() === $pending( $order ) );
do_action( Sync::ACTION, $order->get_id(), 1 );
$check( 'running the task twice does not send it again', 1 === count( $sent ) );

// The API is down, and then recovers.
$sent    = array();
$answers = array( new WP_Error( 'http', 'timed out' ), 503, 201 );
$order   = $new_order();
$order->payment_complete();
$run( $order );
$next = $pending( $order )[0] ?? null;
$wait = $next ? $next->get_schedule()->get_date()->getTimestamp() - time() : 0;
$check( 'a timeout schedules another attempt in a minute', $next && 2 === $next->get_args()[1] && $wait > 50 && $wait <= 60 );
$run( $order );
$run( $order );
$check( 'it recovers', 3 === count( $sent ) && $is_sent( $order ) );
$check( 'every attempt uses the same key', 1 === count( array_unique( array_map( static fn ( $s ) => $s['headers']['Idempotency-Key'], $sent ) ) ) );

// The API refuses the order.
$answers = array( 401 );
$order   = $new_order();
$order->payment_complete();
$run( $order );
$check( 'a refusal is not repeated automatically', array() === $pending( $order ) && ! $is_sent( $order ) );
$actions = apply_filters( 'woocommerce_order_actions', array(), wc_get_order( $order->get_id() ) );
$check( 'a person can send it again', isset( $actions['order_sync_retry'] ) );
do_action( 'woocommerce_order_action_order_sync_retry', wc_get_order( $order->get_id() ) );
$run( $order );
$check( 'and then it is sent', $is_sent( $order ) );

// It gives up after the last attempt.
$answers = array_fill( 0, 6, 500 );
$order   = $new_order();
$order->payment_complete();
$tries = 0;
while ( $pending( $order ) && $tries < 20 ) {
	$run( $order );
	++$tries;
}
$check( 'it stops after six attempts', 6 === $tries && ! $is_sent( $order ) );

// A refund while the order waits.
$sent  = array();
$order = $new_order();
$order->payment_complete();
wc_get_order( $order->get_id() )->update_status( 'cancelled' );
$run( $order );
$check( 'an order cancelled in the meantime is not sent', array() === $sent );

$check( 'unpaid orders are not queued', array() === $pending( $new_order() ) );

// Settings.
$settings = new Settings();
$check( 'http addresses are refused', 'https://api.example.com/orders' === $settings->clean_url( 'http://insecure.example.com' ) );
$check( 'an empty secret keeps the saved one', 'test-secret' === $settings->clean_secret( '' ) );

echo $failed ? "\n$failed failed\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
