<?php

/**
 * Plugin Name: Moylgrove Forms
 * Description: Take details of event bookings
 * Version: 1.2.19
 * Author: Alan Cameron Wills
 * Licence: GPLv2
 */


// https://codex.wordpress.org/Creating_Tables_with_Plugins
// https://developer.wordpress.org/reference/classes/wpdb/

global $moylgrove_forms_version;
$moylgrove_forms_version = '1.2.19';


	const MG_BOOK_STATUS = 1;
	const MG_BOOKED_STATUS = 2;
	const MG_CANCELLED_STATUS = 3;
	const MG_PAY_STATUS = 4;

function moylgrove_forms_install() {
	global $wpdb;
	global $moylgrove_forms_version;

	$table_name = $wpdb->prefix . 'moylgrove_forms';
	
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE $table_name (
		id mediumint(9) NOT NULL AUTO_INCREMENT,
		time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
		name tinytext NOT NULL,
		text text NOT NULL,
		PRIMARY KEY  (id)
	) $charset_collate;";

	require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
	dbDelta( $sql ); // preserve if already exists

	update_option( 'moylgrove_forms_version', $moylgrove_forms_version );
}
register_activation_hook( __FILE__, 'moylgrove_forms_install' );

// Update when version changes 
function myplugin_update_db_check() {
    global $moylgrove_forms_version;
    if ( get_option( 'moylgrove_forms_version' ) != $moylgrove_forms_version ) {
        moylgrove_forms_install();
    }
}
add_action( 'plugins_loaded', 'myplugin_update_db_check' );

register_deactivation_hook( __FILE__, '__return_false' );

function moylgrove_forms_uninstall() {
	delete_option('moylgrove_forms_version');

	// drop our database table
	global $wpdb;
	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}moylgrove_forms");
}
register_uninstall_hook(__FILE__, 'moylgrove_forms_uninstall');

// ---- Delayed email: fires 5 minutes after a booking when payment has not yet been received.
add_action('moylgrove_delayed_email', 'moylgrove_send_delayed_email');

function moylgrove_send_delayed_email($id) {
	$pending = get_transient("moylgrove_pending_email_$id");
	if (!$pending) return; // Transient already deleted — payment was received in time.

	delete_transient("moylgrove_pending_email_$id");

	// Double-check the DB in case payment arrived but the ?paid redirect didn't run
	// (e.g. user closed the browser after PayPal).
	global $wpdb;
	$table_name = $wpdb->prefix . 'moylgrove_forms';
	$row = $wpdb->get_row($wpdb->prepare("SELECT text FROM $table_name WHERE id = %s", $id));
	if ($row) {
		$data  = json_decode($row->text, true);
		$paid  = isset($data['paid'])       ? (float)$data['paid']       : 0;
		$price = isset($data['totalPrice']) ? (float)$data['totalPrice'] : 0;
		if ($price > 0 && $paid >= $price) return; // Already paid — skip.
	}

	$preamble = "IMPORTANT: we have not received your payment, so your booking is not yet confirmed.\n"
		. "To pay, open your booking here: {$pending['post_link']}\n"
		. "If PayPal shows that it has taken your money, please don't pay again: contact info@moylgrove.wales.\n\n";
	moylgrove_send_email(
		$pending['email_template'],
		$pending['state'],
		$pending['post_title'],
		$pending['post_link'],
		$pending['place'],
		$pending['bcc'],
		$preamble
	);
}

/********************************************/
$mgfdir = plugin_dir_path( __FILE__ );
include_once($mgfdir . 'moylgrove-forms-dump.php');
include_once($mgfdir . 'moylgrove-forms-table.php');
include_once($mgfdir . 'moylgrove-forms-paypal.php');
include_once($mgfdir . 'moylgrove-forms-payment-log.php');
include_once($mgfdir . 'moylgrove-forms-layout.php');
include_once($mgfdir . 'moylgrove-forms-custom-form.php');
include_once($mgfdir . 'moylgrove-forms-standard-form.php');
include_once($mgfdir . 'moylgrove-forms-webhook-log.php'); // temporary
if(is_admin()){
	include_once($mgfdir . 'moylgrove-forms-admin.php');
}

/********************************************/


?>