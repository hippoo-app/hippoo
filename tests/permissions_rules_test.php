<?php
// Offline test for the role & permissions grant rules: php tests/permissions_rules_test.php
if ( 'cli' !== PHP_SAPI ) {
    exit;
}

require __DIR__ . '/permissions_stubs.php';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Override result for $method $route as the current user, starting from $permission. */
function decide( $method, $route, $permission = false, $url = array(), $params = array() ) {
    $request = new WP_REST_Request( $method, $route, $url, $params );
    hippoo_permissions_track_request_start( null, array(), $request );
    $result = hippoo_permissions_override_woocommerce_permissions( $permission, 'read', 0, 'any' );
    hippoo_permissions_track_request_end( null, array(), $request );
    return $result;
}

$grant = array(
    'general'  => array( 'enable_access' => 1, 'read_only' => 0 ),
    'products' => array( 'access_products' => 1 ),
);

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

// test_report_routes_denied
as_role( 'warehouse', array( 'warehouse' => $grant ) );
foreach ( array(
    array( 'PUT', '/wc/v3/webhooks/5' ),
    array( 'PUT', '/wc/v3/payment_gateways/bacs' ),
    array( 'POST', '/wc/v3/taxes' ),
    array( 'POST', '/wc/v3/shipping/zones' ),
    array( 'PUT', '/wc/v3/system_status/tools/clear_transients' ),
    array( 'GET', '/wc-analytics/customers' ),
    array( 'GET', '/wc-analytics/reports/orders' ),
    array( 'GET', '/wc/v3/settings/general' ),
    array( 'GET', '/wc/v3/orders' ),
    array( 'POST', '/wc/v3/products/batch' ),
) as $case ) {
    ok( false === decide( $case[0], $case[1] ), "report routes denied: {$case[0]} {$case[1]}" );
}

// test_granted_route_allowed
foreach ( array(
    array( 'GET', '/wc/v3/products' ),
    array( 'PUT', '/wc/v3/products/12' ),
    array( 'GET', '/wc/v3/taxes/classes' ),
    array( 'GET', '/wc/v3/data/countries' ),
    array( 'GET', '/wc/v2/products/12' ),
) as $case ) {
    ok( true === decide( $case[0], $case[1] ), "granted route allowed: {$case[0]} {$case[1]}" );
}

// test_enable_access_off_grants_nothing
$off = $grant;
$off['general']['enable_access'] = 0;
as_role( 'warehouse', array( 'warehouse' => $off ) );
ok( false === decide( 'GET', '/wc/v3/products', false ), 'enable_access off: nothing granted' );
ok( true === decide( 'GET', '/wc/v3/products', true ), 'enable_access off: original permission kept' );

// test_empty_role_entry_grants_nothing
as_role( 'warehouse', array( 'warehouse' => array() ) );
ok( false === decide( 'GET', '/wc/v3/products', false ), 'empty role entry: nothing granted' );

// test_unmanaged_and_admin_unchanged
foreach ( array( 'editor', 'administrator' ) as $role ) {
    as_role( $role, array( 'warehouse' => $grant ) );
    ok( true === decide( 'PUT', '/wc/v3/webhooks/5', true ), "$role: original true kept" );
    ok( false === decide( 'GET', '/wc/v3/products', false ), "$role: original false kept" );
}

// test_logged_out_unchanged
as_role( null, array( 'warehouse' => $grant ) );
ok( false === decide( 'GET', '/wc/v3/products', false ), 'logged out: original false kept' );

// test_read_only_uses_request_method
$read_only = $grant;
$read_only['general']['read_only'] = 1;
as_role( 'warehouse', array( 'warehouse' => $read_only ) );
$_SERVER['REQUEST_METHOD'] = 'GET';
ok( false === decide( 'DELETE', '/wc/v3/products/12', true ), 'read only: request method DELETE denied even when the server method is GET' );
ok( true === decide( 'GET', '/wc/v3/products', false ), 'read only: GET still granted' );
$_SERVER['REQUEST_METHOD'] = 'POST';
ok( true === decide( 'GET', '/wc/v3/products', false ), 'read only: GET granted even when the server method is POST' );
unset( $_SERVER['REQUEST_METHOD'] );

// test_trailing_slash_matches
ok( null !== hippoo_permissions_find_grant_rule( '/wc/v3/shipping_methods/', 'GET' ), 'trailing slash: shipping_methods/' );
ok( null !== hippoo_permissions_find_grant_rule( '/wc/v3/coupons/', 'get' ), 'trailing slash and lower-case method: coupons/' );

// test_unanchored_paths_rejected
foreach ( array(
    '/wc/v3/orders/12/../../settings',
    '/wc/v3/ordersx',
    '/wc/v4/orders',
    '/wc/v1/orders',
    '/wc/v3/settings/general/batch',
    '/wc-hippoo/v1/ext/wc/v3/orders',
    '/wc/v3/payment_gateways/bacs',
    '/x/wc/v3/orders',
    '/wc/v3/orders/12/notes/3/x',
) as $route ) {
    ok( null === hippoo_permissions_find_grant_rule( $route, 'GET' ), "no rule for $route" );
}

// test_invoice_routes
ok( null !== hippoo_permissions_find_grant_rule( '/wc-hippoo-invoice/v1/invoice/7', 'GET' ), 'invoice has a rule' );
ok( null !== hippoo_permissions_find_grant_rule( '/wc-hippoo-invoice/v1/shipping-label/7', 'GET' ), 'shipping label has a rule' );
ok( null === hippoo_permissions_find_grant_rule( '/wc-hippoo-invoice/v1/setting', 'GET' ), 'invoice settings have no rule' );

// test_methods_respected
ok( null === hippoo_permissions_find_grant_rule( '/wc/v3/reports/sales', 'POST' ), 'reports are read only' );
ok( null === hippoo_permissions_find_grant_rule( '/wc/v3/refunds', 'POST' ), 'refunds are read only' );
ok( null === hippoo_permissions_find_grant_rule( '/wc/v3/payment_gateways', 'PUT' ), 'payment gateways are read only' );
ok( null !== hippoo_permissions_find_grant_rule( '/wc/v3/settings/general/woocommerce_store_city', 'PUT' ), 'general settings can be written' );
ok( null === hippoo_permissions_find_grant_rule( '/wc/v3/settings/advanced', 'GET' ), 'other settings groups are not granted' );

// test_path_parameter_override_denied
as_role( 'warehouse', array( 'warehouse' => array( 'general' => array( 'enable_access' => 1 ), 'settings' => array( 'show_shop_settings' => 1 ), 'products' => array( 'access_products' => 1 ) ) ) );
$path = array( 'group_id' => 'general' );
ok( true === decide( 'GET', '/wc/v3/settings/general', false, $path ), 'general settings granted' );
ok( false === decide( 'GET', '/wc/v3/settings/general', false, $path, array( 'group_id' => 'advanced' ) ), 'another group in the query is denied' );
ok( false === decide( 'GET', '/wc/v3/settings/general', false, $path, array( 'group_id' => array( 'general' ) ) ), 'a non-scalar path parameter is denied' );
ok( true === decide( 'PUT', '/wc/v3/products/12', false, array( 'id' => '12' ), array( 'id' => 12 ) ), 'the same id repeated in the body is fine' );

// test_blocklist_ignores_case
as_role( 'warehouse', array( 'warehouse' => $grant ) );
foreach ( array( '/wc/v3/orders', '/WC/V3/orders', '/wc/v3/ORDERS' ) as $route ) {
    ok( is_wp_error( hippoo_permissions_block_unauthorized_access( null, null, new WP_REST_Request( 'GET', $route ) ) ), "blocked: $route" );
}

// test_needs_all_required
as_role( 'warehouse', array( 'warehouse' => array(
    'general' => array( 'enable_access' => 1 ),
    'orders'  => array( 'access_orders' => 1, 'order_details' => 1, 'order_notes' => 0 ),
) ) );
ok( true === decide( 'GET', '/wc/v3/orders/7' ), 'orders granted' );
ok( false === decide( 'GET', '/wc/v3/orders/7/notes' ), 'notes need order_notes too' );
ok( true === decide( 'GET', '/wc/v3/payment_gateways' ), 'gateway list granted with orders' );

// test_no_current_request_returns_original
as_role( 'warehouse', array( 'warehouse' => $grant ) );
ok( false === hippoo_permissions_override_woocommerce_permissions( false, 'read', 0, 'product' ), 'no request: original false kept' );
ok( true === hippoo_permissions_override_woocommerce_permissions( true, 'read', 0, 'product' ), 'no request: original true kept' );

// test_nested_request_restores_outer
$outer = new WP_REST_Request( 'GET', '/wc/v3/products' );
$inner = new WP_REST_Request( 'PUT', '/wc/v3/webhooks/5' );
hippoo_permissions_track_request_start( null, array(), $outer );
hippoo_permissions_track_request_start( null, array(), $inner );
ok( false === hippoo_permissions_override_woocommerce_permissions( false, 'edit', 5, 'webhooks' ), 'nested: inner request judged on its own route' );
hippoo_permissions_track_request_end( null, array(), $inner );
ok( '/wc/v3/products' === hippoo_permissions_current_request()->get_route(), 'nested: outer request current again' );
ok( true === hippoo_permissions_override_woocommerce_permissions( false, 'read', 0, 'product' ), 'nested: outer request still granted' );
hippoo_permissions_track_request_end( null, array(), $outer );
ok( null === hippoo_permissions_current_request(), 'nested: nothing current after both end' );

// test_tracking_passes_response_through
$error = new WP_Error( 'x' );
ok( $error === hippoo_permissions_track_request_start( $error, array(), $outer ), 'tracking returns the response unchanged (start)' );
ok( $error === hippoo_permissions_track_request_end( $error, array(), $outer ), 'tracking returns the response unchanged (end)' );

// test_table_shape
$rules = hippoo_permissions_grant_rules();
ok( 21 === count( $rules ), 'grant table has 21 rows' );
foreach ( $rules as $i => $rule ) {
    ok( false !== @preg_match( $rule['pattern'], '' ), "row $i pattern compiles" );
}

finish();
