<?php
/**
 * Plugin Name: Quote Harbor
 * Description: Dynamic quote builder with admin management and frontend AJAX quote request form.
 * Version: 1.0.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Author: Robbie Calvin
 * Author URI: https://robbiecalvin.com
 * Text Domain: quote-harbor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'RCLQH_PLUGIN_VERSION', '1.0.1' );
define( 'RCLQH_PLUGIN_FILE', __FILE__ );
define( 'RCLQH_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'RCLQH_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'RCLQH_OPTION_SETTINGS', 'quick_woo_quotes_settings' );
define( 'RCLQH_OPTION_CUSTOM_FIELDS', 'quick_woo_quotes_custom_fields' );
define( 'RCLQH_OPTION_INVOICE_TEMPLATE', 'quick_woo_quotes_invoice_template' );
define( 'RCLQH_OPTION_QF_FIELD_PRICING', 'quick_woo_quotes_qf_field_pricing' );
define( 'RCLQH_OPTION_QF_FORM_CONFIG', 'quick_woo_quotes_qf_form_config' );
define( 'RCLQH_OPTION_QF_SUBMISSION_QUOTE_MAP', 'quick_woo_quotes_qf_submission_quote_map' );
define( 'RCLQH_OPTION_INVOICE_TOKENS', 'quick_woo_quotes_invoice_tokens' );

require_once RCLQH_PLUGIN_DIR . 'includes/class-rclqh-activator.php';
require_once RCLQH_PLUGIN_DIR . 'includes/class-rclqh-admin.php';
require_once RCLQH_PLUGIN_DIR . 'includes/class-rclqh-ajax.php';
require_once RCLQH_PLUGIN_DIR . 'includes/class-rclqh-shortcode.php';

register_activation_hook( RCLQH_PLUGIN_FILE, array( 'RCLQH_Activator', 'activate' ) );

/**
 * Initialize plugin classes.
 *
 * @return void
 */
function rclqh_init_plugin() {
	if ( class_exists( 'QQUO_Admin' ) ) {
        add_action( 'admin_notices', 'rclqh_legacy_notice' );
        return;
    }

    if ( is_admin() ) {
        new RCLQH_Admin();
    }
	new RCLQH_Ajax();
	new RCLQH_Shortcode();
}
add_action( 'plugins_loaded', 'rclqh_init_plugin' );



function rclqh_legacy_notice() {
    if ( current_user_can( 'manage_options' ) ) {
        echo '<div class="notice notice-warning"><p>';
        esc_html_e( 'Deactivate the original quotes plugin before using Quote Harbor with the same records.', 'quote-harbor' );
        echo '</p></div>';
    }
}

function rclqh_sync_paid_order( $order_id ) {
    $order = wc_get_order( $order_id );
    if ( ! $order || ! $order->is_paid() ) {
        return;
    }

    $quote_id = absint( $order->get_meta( '_rclqh_quote_id' ) );
    if ( ! $quote_id ) {
        return;
    }

    global $wpdb;
    // The quote status is stored in the plugin's own table and is updated atomically.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        $wpdb->prepare(
            "UPDATE %i SET status = 'approved' WHERE id = %d AND payment_order_id = %d AND due_today = %s AND status = 'pending'",
            $wpdb->prefix . 'quick_quotes',
            $quote_id,
            $order->get_id(),
            wc_format_decimal( $order->get_total(), 2 )
        )
    );
}
add_action( 'woocommerce_payment_complete', 'rclqh_sync_paid_order' );
add_action( 'woocommerce_order_status_processing', 'rclqh_sync_paid_order' );
add_action( 'woocommerce_order_status_completed', 'rclqh_sync_paid_order' );

function rclqh_payment_order_statuses( $statuses, $order ) {
    $id = absint( $order->get_meta( '_rclqh_quote_id' ) );
    if ( ! $id ) {
        return $statuses;
    }

    global $wpdb;
    // Validate the exact order and amount before WooCommerce offers payment.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $pending = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT id FROM %i WHERE id = %d AND payment_order_id = %d AND due_today = %s AND status = 'pending'",
            $wpdb->prefix . 'quick_quotes',
            $id,
            $order->get_id(),
            wc_format_decimal( $order->get_total(), 2 )
        )
    );

    return $pending ? $statuses : array();
}
add_filter( 'woocommerce_valid_order_statuses_for_payment', 'rclqh_payment_order_statuses', 10, 2 );

/**
 * Sign the handoff separately from the public estimate URL.
 */
function rclqh_get_consultation_link( $url, $quote_id ) {
    $target = wp_parse_url( $url );
    $site = wp_parse_url( home_url( '/' ) );
    foreach ( array( 'scheme', 'host', 'port' ) as $part ) {
        if ( ( $target[ $part ] ?? '' ) !== ( $site[ $part ] ?? '' ) ) {
            return $url;
        }
    }

    return add_query_arg(
        array(
            'rclqh_quote_id'       => absint( $quote_id ),
            'rclqh_booking_token'  => hash_hmac( 'sha256', 'quote-harbor-booking:' . absint( $quote_id ), wp_salt( 'auth' ) ),
        ),
        $url
    );
}

function rclqh_get_consultation_quote( $quote_id ) {
    global $wpdb;
    // The booking handoff reads only the minimum fields from the quote record.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $wpdb->get_row(
        $wpdb->prepare(
            "SELECT client_name, client_email, due_today FROM %i WHERE id = %d AND payment_mode = 'consultation' AND status = 'pending' AND payment_order_id = 0",
            $wpdb->prefix . 'quick_quotes',
            absint( $quote_id )
        ),
        ARRAY_A
    );
}

function rclqh_get_consultation_context( $quote_id, $token ) {
    $expected = hash_hmac( 'sha256', 'quote-harbor-booking:' . absint( $quote_id ), wp_salt( 'auth' ) );
    if ( ! is_string( $token ) || ! hash_equals( $expected, $token ) ) {
        return array();
    }

    $quote = rclqh_get_consultation_quote( $quote_id );
    return $quote && is_email( $quote['client_email'] ) ? $quote + array( 'email' => $quote['client_email'] ) : array();
}

function rclqh_consultation_is_payable( $quote_id, $due ) {
    $quote = rclqh_get_consultation_quote( $quote_id );
    return $quote && number_format( (float) $quote['due_today'], 2, '.', '' ) === number_format( (float) $due, 2, '.', '' );
}

function rclqh_approve_paid_consultation( $quote_id, $due, $order ) {
    if ( ! $order->is_paid() || 'schedule-harbor' !== $order->get_created_via() || ! $order->get_meta( '_rclsh_appointment_id' ) || (float) $due <= 0 ) {
        return;
    }

    global $wpdb;
    // Conditional update confirms the original quote amount and prevents duplicate approval.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        $wpdb->prepare(
            "UPDATE %i SET status = 'approved' WHERE id = %d AND due_today = %s AND payment_mode = 'consultation' AND status = 'pending' AND payment_order_id = 0",
            $wpdb->prefix . 'quick_quotes', absint( $quote_id ), number_format( (float) $due, 2, '.', '' )
        )
    );
}
add_action( 'rclsh_consultation_paid', 'rclqh_approve_paid_consultation', 10, 3 );
