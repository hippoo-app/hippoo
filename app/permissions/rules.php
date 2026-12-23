<?php
/**
 * Hippoo Permissions – which WooCommerce REST routes a managed role may be granted
 *
 * A role managed in Hippoo's Role & permissions settings is given extra WooCommerce
 * REST access only for the routes below (the ones the Hippoo app uses), and only when
 * the role holds every permission the row needs. Anything else is left to
 * WooCommerce's own capability check.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ---------------------------------------------------------------------------
// Grant table
// ---------------------------------------------------------------------------

/**
 * Routes a managed role can be granted.
 *
 * Each row: 'pattern' (anchored regex on the route without trailing slash),
 * 'methods' (empty = any method) and 'needs' (section/key pairs that must all be granted).
 *
 * No wc/v1: its responses don't run through Hippoo's field filters.
 */
function hippoo_permissions_grant_rules() {
    $read = array( 'GET', 'HEAD' );
    $any  = array();

    $rows = array(
        array( 'wc/v[23]/orders(?:/\d+)?', $any, array( array( 'orders', 'access_orders' ) ) ),
        array( 'wc/v[23]/orders/\d+/notes(?:/\d+)?', $any, array( array( 'orders', 'access_orders' ), array( 'orders', 'order_details' ), array( 'orders', 'order_notes' ) ) ),
        array( 'wc/v[23]/(?:orders/\d+/)?refunds(?:/\d+)?', $read, array( array( 'orders', 'access_orders' ), array( 'orders', 'order_details' ), array( 'orders', 'order_totals' ) ) ),
        array( 'wc/v[23]/products(?:/\d+)?', $any, array( array( 'products', 'access_products' ) ) ),
        array( 'wc/v[23]/products/\d+/variations(?:/\d+)?', $any, array( array( 'products', 'access_products' ) ) ),
        array( 'wc/v[23]/products/categories(?:/\d+)?', $any, array( array( 'products', 'access_categories' ) ) ),
        array( 'wc/v[23]/products/tags(?:/\d+)?', $any, array( array( 'products', 'access_tags' ) ) ),
        array( 'wc/v[23]/products/brands(?:/\d+)?', $any, array( array( 'products', 'access_brands' ) ) ),
        array( 'wc/v[23]/products/shipping_classes(?:/\d+)?', $any, array( array( 'products', 'access_shipping_classes' ) ) ),
        array( 'wc/v[23]/products/attributes(?:/\d+(?:/terms(?:/\d+)?)?)?', $any, array( array( 'products', 'access_attributes' ) ) ),
        array( 'wc/v[23]/products/reviews(?:/\d+)?', $any, array( array( 'reviews', 'access_reviews' ) ) ),
        array( 'wc/v[23]/customers(?:/\d+)?', $any, array( array( 'customers', 'access_customers' ) ) ),
        array( 'wc/v[23]/coupons(?:/\d+)?', $any, array( array( 'coupons', 'access_coupons' ) ) ),
        array( 'wc/v[23]/reports/(?:sales|top_sellers|orders/totals)', $read, array( array( 'analytics', 'show_sale_analytics' ) ) ),
        array( 'wc/v[23]/settings/general(?:/(?!batch$)[\w-]+)?', $any, array( array( 'settings', 'show_shop_settings' ) ) ),
        array( 'wc/v[23]/data/(?:currencies(?:/current)?|countries)', $read, array( array( 'general', 'enable_access' ) ) ),
        array( 'wc/v[23]/shipping_methods', $read, array( array( 'general', 'enable_access' ) ) ),
        array( 'wc/v[23]/payment_gateways', $read, array( array( 'orders', 'access_orders' ) ) ),
        array( 'wc/v[23]/taxes/classes', $read, array( array( 'products', 'access_products' ) ) ),
        // Hippoo's own invoice routes reuse WooCommerce's customer permission check.
        array( 'wc-hippoo-invoice/v1/invoice/\d+', $read, array( array( 'orders', 'access_orders' ), array( 'orders', 'order_details' ), array( 'orders', 'invoice' ) ) ),
        array( 'wc-hippoo-invoice/v1/shipping-label/\d+', $read, array( array( 'orders', 'access_orders' ), array( 'orders', 'order_details' ), array( 'orders', 'shipping_label' ) ) ),
    );

    $rules = array();
    foreach ( $rows as $row ) {
        $rules[] = array(
            'pattern' => '#^/' . $row[0] . '$#',
            'methods' => $row[1],
            'needs'   => $row[2],
        );
    }

    return $rules;
}

/** First grant row matching the route and method, or null. */
function hippoo_permissions_find_grant_rule( $route, $method ) {
    $route  = untrailingslashit( (string) $route );
    $method = strtoupper( (string) $method );

    foreach ( hippoo_permissions_grant_rules() as $rule ) {
        if ( ! empty( $rule['methods'] ) && ! in_array( $method, $rule['methods'], true ) ) {
            continue;
        }

        if ( preg_match( $rule['pattern'], $route ) ) {
            return $rule;
        }
    }

    return null;
}

/** Whether a request method changes data. */
function hippoo_permissions_is_write_method( $method ) {
    return ! in_array( strtoupper( (string) $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true );
}

/**
 * Whether every parameter in the route's path is the one WordPress will use.
 *
 * A query or body parameter of the same name wins over the path, so
 * settings/general?group_id=advanced would otherwise reach another settings group.
 */
function hippoo_permissions_path_params_are_effective( $request ) {
    foreach ( (array) $request->get_url_params() as $key => $value ) {
        $effective = $request->get_param( $key );

        if ( ! is_scalar( $effective ) || (string) $effective !== (string) $value ) {
            return false;
        }
    }

    return true;
}

/** Whether the current user's Hippoo role is granted this request. */
function hippoo_permissions_request_is_granted( $request ) {
    if ( true !== hippoo_permissions_has_role_access( 'general', 'enable_access' ) ) {
        return false;
    }

    $rule = hippoo_permissions_find_grant_rule( $request->get_route(), $request->get_method() );

    if ( null === $rule || ! hippoo_permissions_path_params_are_effective( $request ) ) {
        return false;
    }

    foreach ( $rule['needs'] as $need ) {
        if ( true !== hippoo_permissions_has_role_access( $need[0], $need[1] ) ) {
            return false;
        }
    }

    return true;
}


// ---------------------------------------------------------------------------
// Current REST request
// ---------------------------------------------------------------------------

// WooCommerce's permission filter is not told which route is being checked, so the
// request being handled is tracked here. A stack, because a callback can run another
// request (rest_do_request, batch) before its own finishes.

/** Stack of REST requests being handled. */
function &hippoo_permissions_request_stack() {
    static $stack = array();
    return $stack;
}

/** rest_request_before_callbacks: a request is about to be checked and run. */
function hippoo_permissions_track_request_start( $response, $handler, $request ) {
    $stack   = &hippoo_permissions_request_stack();
    $stack[] = $request;
    return $response;
}

/**
 * rest_request_after_callbacks: that request is done.
 *
 * Removes this request and anything left above it, so one missed end can't leave a
 * finished request current.
 */
function hippoo_permissions_track_request_end( $response, $handler, $request ) {
    $stack = &hippoo_permissions_request_stack();

    for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
        if ( $stack[ $i ] === $request ) {
            array_splice( $stack, $i );
            break;
        }
    }

    return $response;
}

/** The REST request being handled, or null outside a REST request. */
function hippoo_permissions_current_request() {
    $stack = &hippoo_permissions_request_stack();
    $top   = end( $stack );
    return $top instanceof WP_REST_Request ? $top : null;
}
