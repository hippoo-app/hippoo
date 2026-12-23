<?php
// WordPress stubs for the offline role & permissions tests. Loads the permissions module.
if ( 'cli' !== PHP_SAPI ) {
    exit;
}

define( 'ABSPATH', sys_get_temp_dir() . '/' );

class WP_Error {
    public $code;
    function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
}

class WP_REST_Request {
    private $method;
    private $route;
    private $url;
    private $params;
    /** $url: parameters from the path. $params: query or body parameters, which win over the path as in WordPress. */
    function __construct( $method = 'GET', $route = '', $url = array(), $params = array() ) {
        $this->method = $method;
        $this->route  = $route;
        $this->url    = $url;
        $this->params = $params;
    }
    function get_url_params() { return $this->url; }
    function get_param( $key ) { return $this->params[ $key ] ?? $this->url[ $key ] ?? null; }
    function get_method() { return $this->method; }
    function get_route() { return $this->route; }
}

class WP_REST_Response {
    private $data;
    function __construct( $data = null ) { $this->data = $data; }
    function get_data() { return $this->data; }
    function set_data( $data ) { $this->data = $data; }
}

class Test_User {
    public $roles;
    function __construct( $roles ) { $this->roles = $roles; }
    function exists() { return ! empty( $this->roles ); }
}

function add_action() {}
function add_filter() {}
function __( $text ) { return $text; }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function wp_get_current_user() { return new Test_User( $GLOBALS['__roles'] ); }
function is_user_logged_in() { return ! empty( $GLOBALS['__roles'] ); }
function current_user_can( $capability ) { return in_array( $capability, $GLOBALS['__caps'] ?? array(), true ); }
function get_option( $name, $default = false ) {
    return 'hippoo_permissions_settings' === $name ? $GLOBALS['__settings'] : $default;
}

/** Act as a user with $role (null = logged out) under the given Hippoo settings. */
function as_role( $role, $settings ) {
    $GLOBALS['__roles']    = null === $role ? array() : array( $role );
    $GLOBALS['__settings'] = $settings;
}

$GLOBALS['__fail'] = 0;

function ok( $condition, $message ) {
    echo ( $condition ? 'ok   ' : 'FAIL ' ) . $message . "\n";
    if ( ! $condition ) {
        $GLOBALS['__fail']++;
    }
}

function finish() {
    echo $GLOBALS['__fail'] ? "\n{$GLOBALS['__fail']} failed\n" : "\nall passed\n";
    exit( $GLOBALS['__fail'] ? 1 : 0 );
}

as_role( null, array() );

require __DIR__ . '/../app/permissions/permissions.php';
