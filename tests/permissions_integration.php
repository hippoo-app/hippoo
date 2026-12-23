<?php
// Role & permissions check over HTTP, for a throwaway shop only:
//   wp eval-file permissions_integration.php
// Creates temporary roles, users, a product, a webhook and an order, and removes them at the end.
if ( ! defined( 'WP_CLI' ) ) {
    exit;
}

$old_settings = get_option( 'hippoo_permissions_settings', null );
$cleanup      = array();
$fail         = 0;

$ok = function ( $condition, $message ) use ( &$fail ) {
    echo ( $condition ? 'ok   ' : 'FAIL ' ) . $message . "\n";
    $fail += $condition ? 0 : 1;
};

register_shutdown_function( function () use ( &$cleanup, $old_settings ) {
    foreach ( array_reverse( $cleanup ) as $undo ) {
        $undo();
    }
    if ( null === $old_settings ) {
        delete_option( 'hippoo_permissions_settings' );
    } else {
        update_option( 'hippoo_permissions_settings', $old_settings );
    }
    echo "cleaned up\n";
} );

$auth = array();
foreach ( array( 'hippoo_t_warehouse', 'hippoo_t_off' ) as $role ) {
    add_role( $role, $role, array( 'read' => true ) );
    $user_id = wp_insert_user( array( 'user_login' => $role, 'user_pass' => wp_generate_password( 32 ), 'user_email' => "$role@shop.example", 'role' => $role ) );
    if ( is_wp_error( $user_id ) ) {
        WP_CLI::error( $user_id->get_error_message() );
    }
    $password      = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'test' ) );
    $auth[ $role ] = 'Basic ' . base64_encode( $role . ':' . $password[0] );
    $cleanup[]     = function () use ( $user_id, $role ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( $user_id );
        remove_role( $role );
    };
}

$call = function ( $role, $method, $route, $body = null, $query = array() ) use ( $auth ) {
    $response = wp_remote_request(
        add_query_arg( array( 'rest_route' => $route ) + $query, 'http://localhost/index.php' ),
        array(
            'method'      => $method,
            'timeout'     => 60,
            'redirection' => 0,
            'headers'     => array( 'Authorization' => $auth[ $role ], 'Content-Type' => 'application/json' ),
            'body'        => null === $body ? null : wp_json_encode( $body ),
        )
    );
    if ( is_wp_error( $response ) ) {
        WP_CLI::error( $response->get_error_message() );
    }
    return array( wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
};

$settings = function ( $warehouse ) {
    $off = $warehouse;
    $off['general']['enable_access'] = 0;
    update_option( 'hippoo_permissions_settings', array( 'hippoo_t_warehouse' => $warehouse, 'hippoo_t_off' => $off ) );
};

$grant = array(
    'general'  => array( 'enable_access' => 1, 'read_only' => 0 ),
    'products' => array( 'access_products' => 1 ),
);

$product = new WC_Product_Simple();
$product->set_name( 'Hippoo permissions test' );
$product->set_regular_price( '5' );
$product_id = $product->save();
$cleanup[]  = function () use ( $product_id ) {
    $product = wc_get_product( $product_id );
    if ( $product ) {
        $product->delete( true );
    }
};

$admins  = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$webhook = new WC_Webhook();
$webhook->set_name( 'Hippoo permissions test' );
$webhook->set_user_id( (int) $admins[0] );
$webhook->set_topic( 'order.created' );
$webhook->set_status( 'paused' );
$webhook->set_delivery_url( 'https://example.invalid/hook' );
$webhook_id = $webhook->save();
$cleanup[]  = function () use ( $webhook_id ) {
    ( new WC_Webhook( $webhook_id ) )->delete( true );
};
$webhook_url = function () use ( $webhook_id ) {
    return $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT delivery_url FROM {$GLOBALS['wpdb']->prefix}wc_webhooks WHERE webhook_id = %d", $webhook_id ) );
};

// --- Not granted ---
$settings( $grant );
$other = array( 'delivery_url' => 'https://example.invalid/other' );
$denied = array(
    array( 'GET', '/wc-analytics/customers', null ),
    array( 'GET', '/wc-analytics/reports/customers', null ),
    array( 'GET', '/wc-analytics/orders', null ),
    array( 'GET', '/wc-analytics/reports/orders', null ),
    array( 'GET', '/wc/v3/orders', null ),
    array( 'GET', '/wc/v3/payment_gateways', null ),
    array( 'GET', '/wc/v3/webhooks', null ),
    array( 'PUT', "/wc/v3/webhooks/$webhook_id", $other ),
    array( 'POST', '/wc/v3/webhooks/batch', array( 'update' => array( array( 'id' => $webhook_id ) + $other ) ) ),
    array( 'PUT', '/wc/v3/payment_gateways/bacs', array() ),
    array( 'POST', '/wc/v3/taxes', array( 'name' => 'Hippoo test', 'rate' => '99' ) ),
    array( 'POST', '/wc/v3/shipping/zones', array( 'name' => 'Hippoo test' ) ),
    array( 'PUT', '/wc/v3/system_status/tools/clear_transients', array( 'confirm' => true ) ),
);
foreach ( $denied as $case ) {
    list( $status, $data ) = $call( 'hippoo_t_warehouse', $case[0], $case[1], $case[2] );
    $ok( 403 === $status, "denied: {$case[0]} {$case[1]} ($status)" );
    if ( 201 === $status && '/wc/v3/taxes' === $case[1] ) {
        WC_Tax::_delete_tax_rate( $data['id'] );
    } elseif ( 201 === $status && '/wc/v3/shipping/zones' === $case[1] ) {
        WC_Shipping_Zones::delete_zone( $data['id'] );
    }
}
$call( 'hippoo_t_warehouse', 'POST', '/batch/v1', array( 'requests' => array( array( 'method' => 'PUT', 'path' => "/wc/v3/webhooks/$webhook_id", 'body' => $other ) ) ) );
$ok( 'https://example.invalid/hook' === $webhook_url(), 'webhook address unchanged after every attempt' );

// --- Granted ---
foreach ( array(
    array( 'GET', '/wc/v3/products', null ),
    array( 'PUT', "/wc/v3/products/$product_id", array( 'regular_price' => '6' ) ),
    array( 'GET', '/wc/v3/taxes/classes', null ),
    array( 'GET', '/wc/v3/data/countries', null ),
    array( 'GET', '/wc/v3/data/currencies/current', null ),
    array( 'GET', '/wc/v3/shipping_methods/', null ),
) as $case ) {
    list( $status ) = $call( 'hippoo_t_warehouse', $case[0], $case[1], $case[2] );
    $ok( 200 === $status, "granted: {$case[0]} {$case[1]} ($status)" );
}

// --- Access switched off ---
foreach ( array( '/wc/v3/products', '/wc/v3/payment_gateways', '/wc-analytics/customers', '/wc/v3/data/countries' ) as $route ) {
    list( $status ) = $call( 'hippoo_t_off', 'GET', $route );
    $ok( 403 === $status, "access off: GET $route ($status)" );
}

// --- Read only ---
$read_only = $grant;
$read_only['general']['read_only'] = 1;
$settings( $read_only );
list( $status ) = $call( 'hippoo_t_warehouse', 'GET', "/wc/v3/products/$product_id", null, array( '_method' => 'DELETE', 'force' => 'true' ) );
$ok( 403 === $status, "read only: GET with _method=DELETE denied ($status)" );
list( $status ) = $call( 'hippoo_t_warehouse', 'GET', "/wc/v3/products/$product_id" );
$ok( 200 === $status, "read only: product still there and readable ($status)" );

// --- Orders without customer info ---
$settings( array(
    'general' => array( 'enable_access' => 1 ),
    'orders'  => array( 'access_orders' => 1, 'order_details' => 1, 'customer_info' => 0 ),
) );
list( $status, $orders ) = $call( 'hippoo_t_warehouse', 'GET', '/wc/v3/orders', null, array( 'status' => 'completed' ) );
$ok( 200 === $status && $orders && array( '' ) === array_values( array_unique( array_column( $orders, 'order_key' ) ) ), "completed orders come without a key ($status, " . count( (array) $orders ) . ' orders)' );
list( $status, $order ) = $call( 'hippoo_t_warehouse', 'POST', '/wc/v3/orders', array( 'status' => 'pending', 'fee_lines' => array( array( 'name' => 'Test', 'total' => '5' ) ) ) );
$ok( 201 === $status && ! empty( $order['order_key'] ), "new unpaid order has its key for the pay link ($status)" );
if ( 201 === $status ) {
    $order_id  = $order['id'];
    $cleanup[] = function () use ( $order_id ) {
        wc_get_order( $order_id )->delete( true );
    };
    list( $status, $order ) = $call( 'hippoo_t_warehouse', 'GET', "/wc/v3/orders/$order_id" );
    $ok( 200 === $status && ! empty( $order['order_key'] ), "unpaid order still has its key when read ($status)" );
}
list( $status, $gateways ) = $call( 'hippoo_t_warehouse', 'GET', '/wc/v3/payment_gateways' );
$ok( 200 === $status && $gateways && ! array_filter( array_column( $gateways, 'settings' ) ) && ! array_key_exists( 'settings', $gateways[0] ), "gateway list has no settings ($status)" );

// --- Every route the app uses, for a role with everything switched on ---
$all = array( 'general' => array( 'enable_access' => 1 ) );
foreach ( hippoo_permissions_grant_rules() as $rule ) {
    foreach ( $rule['needs'] as $need ) {
        $all[ $need[0] ][ $need[1] ] = 1;
    }
}
$all['orders']['customer_info'] = 1;
$settings( $all );
foreach ( array(
    'orders', 'refunds', 'products', "products/$product_id", "products/$product_id/variations", 'products/categories', 'products/tags',
    'products/brands', 'products/shipping_classes', 'products/attributes', 'products/reviews', 'customers', 'coupons', 'reports/sales',
    'reports/top_sellers', 'reports/orders/totals', 'settings/general', 'settings/general/woocommerce_store_city', 'data/countries',
    'data/currencies', 'shipping_methods', 'payment_gateways', 'taxes/classes',
) as $route ) {
    list( $status ) = $call( 'hippoo_t_warehouse', 'GET', "/wc/v3/$route" );
    $ok( 200 === $status, "full access: GET $route ($status)" );
}

$crud = function ( $route, $create, $update ) use ( $call, $ok ) {
    list( $created, $item ) = $call( 'hippoo_t_warehouse', 'POST', "/wc/v3/$route", $create );
    $id = $item['id'] ?? 0;
    list( $updated ) = $call( 'hippoo_t_warehouse', 'PUT', "/wc/v3/$route/$id", $update );
    list( $deleted ) = $call( 'hippoo_t_warehouse', 'DELETE', "/wc/v3/$route/$id", null, array( 'force' => 'true' ) );
    $ok( array( 201, 200, 200 ) === array( $created, $updated, $deleted ), "full access: create, edit, delete $route ($created, $updated, $deleted)" );
};
$name = 'Hippoo permissions test ' . wp_rand();
$crud( 'orders', array( 'status' => 'pending' ), array( 'customer_note' => 'x' ) );
$crud( 'products', array( 'name' => $name ), array( 'name' => "$name 2" ) );
foreach ( array( 'categories', 'tags', 'brands', 'shipping_classes', 'attributes' ) as $terms ) {
    $crud( "products/$terms", array( 'name' => 'Hippoo test ' . wp_rand( 1, 9999 ) ), array( 'name' => 'Hippoo test ' . wp_rand( 1, 9999 ) ) );
}
$crud( 'products/reviews', array( 'product_id' => $product_id, 'review' => $name, 'reviewer' => 'T', 'reviewer_email' => 't@shop.example' ), array( 'review' => "$name 2" ) );
$crud( 'coupons', array( 'code' => 'hippoo-test-' . wp_rand(), 'amount' => '1' ), array( 'amount' => '2' ) );
$crud( 'customers', array( 'email' => 'hippoo-t-' . wp_rand() . '@shop.example' ), array( 'first_name' => 'T' ) );
list( $status ) = $call( 'hippoo_t_warehouse', 'PUT', '/wc/v3/settings/general/woocommerce_store_city', array( 'value' => get_option( 'woocommerce_store_city' ) ) );
$ok( 200 === $status, "full access: edit a general setting ($status)" );
if ( ! empty( $order_id ) ) {
    list( $status ) = $call( 'hippoo_t_warehouse', 'POST', "/wc/v3/orders/$order_id/notes", array( 'note' => 'x' ) );
    $ok( 201 === $status, "full access: add an order note ($status)" );
}

// --- Ways around the granted routes ---
foreach ( array(
    array( 'GET', '/wc/v3/settings/general', null, array( 'group_id' => 'advanced' ) ),
    array( 'GET', '/wc/v2/settings/general', null, array( 'group_id' => 'products' ) ),
    array( 'PUT', '/wc/v3/settings/general/woocommerce_cart_page_id', array( 'group_id' => 'advanced', 'value' => (string) get_option( 'woocommerce_cart_page_id' ) ), array() ),
    array( 'POST', '/wc/v3/settings/general/batch', array( 'update' => array() ), array() ),
    array( 'GET', '/wc/v1/orders', null, array() ),
    array( 'GET', '/wc/v1/products', null, array() ),
) as $case ) {
    list( $status ) = $call( 'hippoo_t_warehouse', $case[0], $case[1], $case[2], $case[3] );
    $ok( 403 === $status, "not a way around: {$case[0]} {$case[1]} " . wp_json_encode( $case[3] ) . " ($status)" );
}
$no_customer = $all;
$no_customer['orders']['customer_info'] = 0;
$settings( $no_customer );
$paid = wc_create_order();
$fee  = new WC_Order_Item_Fee();
$fee->set_name( 'Test' );
$fee->set_total( '5' );
$paid->add_item( $fee );
$paid->calculate_totals();
$paid->set_status( 'completed' );
$paid_id   = $paid->save();
$cleanup[] = function () use ( $paid_id ) {
    wc_get_order( $paid_id )->delete( true );
};
list( $status, $order ) = $call( 'hippoo_t_warehouse', 'PUT', "/wc/v3/orders/$paid_id", array( 'status' => 'pending' ) );
$ok( 200 === $status && '' === $order['order_key'], "paid order set back to pending keeps its key hidden ($status)" );
$settings( $all );

// --- Invoice and shipping label (Hippoo routes that use WooCommerce's permission check) ---
$old_hippoo = get_option( 'hippoo_settings' );
$cleanup[]  = function () use ( $old_hippoo ) {
    update_option( 'hippoo_settings', $old_hippoo );
};
update_option( 'hippoo_settings', array( 'invoice_plugin_enabled' => true ) + (array) $old_hippoo );
if ( ! empty( $order_id ) ) {
    foreach ( array( 'invoice' => 'invoice', 'shipping-label' => 'shipping_label' ) as $path => $key ) {
        $all['orders'][ $key ] = 1;
        $settings( $all );
        list( $status ) = $call( 'hippoo_t_warehouse', 'GET', "/wc-hippoo-invoice/v1/$path/$order_id" );
        $ok( 200 === $status, "$path opens when switched on ($status)" );
        $all['orders'][ $key ] = 0;
        $settings( $all );
        list( $status ) = $call( 'hippoo_t_warehouse', 'GET', "/wc-hippoo-invoice/v1/$path/$order_id" );
        $ok( 403 === $status, "$path denied when switched off ($status)" );
    }
}
list( $status ) = $call( 'hippoo_t_warehouse', 'PUT', '/wc-hippoo-invoice/v1/setting', new stdClass() );
$ok( 403 === $status, "invoice settings can't be changed ($status)" );

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
