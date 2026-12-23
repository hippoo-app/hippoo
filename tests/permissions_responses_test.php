<?php
// Offline test for order and payment gateway response filtering: php tests/permissions_responses_test.php
if ( 'cli' !== PHP_SAPI ) {
    exit;
}

require __DIR__ . '/permissions_stubs.php';

class Test_Order {
    private $needs_payment;
    function __construct( $needs_payment ) { $this->needs_payment = $needs_payment; }
    function needs_payment() { return $this->needs_payment; }
}

/** Filtered [order_key, payment_url] for an order. */
function order_keys( $needs_payment ) {
    $response = new WP_REST_Response( array(
        'order_key'   => 'wc_order_abc',
        'payment_url' => 'https://shop/pay/?key=wc_order_abc',
        'billing'     => array( 'email' => 'a@example.com' ),
        'shipping'    => array(),
    ) );
    $data = hippoo_permissions_filter_orders_response( $response, new Test_Order( $needs_payment ), new WP_REST_Request() )->get_data();
    return array( $data['order_key'], $data['payment_url'] );
}

function orders_role( $details, $customer ) {
    as_role( 'warehouse', array( 'warehouse' => array(
        'general' => array( 'enable_access' => 1 ),
        'orders'  => array( 'access_orders' => 1, 'order_details' => $details, 'customer_info' => $customer ),
    ) ) );
}

$kept   = array( 'wc_order_abc', 'https://shop/pay/?key=wc_order_abc' );
$hidden = array( '', '' );

orders_role( 1, 0 );
ok( $hidden === order_keys( false ), 'paid order, no customer info: key hidden' );
ok( $kept === order_keys( true ), 'unpaid order, no customer info: key kept for the pay link' );
orders_role( 0, 1 );
ok( $hidden === order_keys( false ), 'paid order, no details: key hidden' );
ok( $kept === order_keys( true ), 'unpaid order, no details: key kept for the pay link' );
orders_role( 1, 1 );
ok( $kept === order_keys( false ), 'paid order, details and customer info: key kept' );

$gateway = array(
    'id'                 => 'bacs',
    'title'              => 'Bank',
    'description'        => 'Pay by bank',
    'order'              => 1,
    'enabled'            => true,
    'method_title'       => 'Direct bank transfer',
    'method_description' => 'x',
    'method_supports'    => array( 'products' ),
    'settings'           => array( 'secret_key' => array( 'value' => 's' ) ),
);
$filter = function () use ( $gateway ) {
    return hippoo_permissions_filter_payment_gateway_response( new WP_REST_Response( $gateway ), null, new WP_REST_Request() )->get_data();
};

ok( array( 'id', 'title', 'description', 'order', 'enabled', 'method_title' ) === array_keys( $filter() ), 'managed role: gateway trimmed' );

foreach ( array( 'administrator', 'editor' ) as $role ) {
    as_role( $role, array( 'warehouse' => array() ) );
    ok( $kept === order_keys( false ), "$role: order key untouched" );
    ok( $gateway === $filter(), "$role: gateway untouched" );
}

finish();
