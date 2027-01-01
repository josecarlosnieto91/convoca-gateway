<?php

/**
 * Convoca Gateway
 *
 * @package    Convoca\Gateway
 * @subpackage Convoca-gateway
 *
 * @copyright  Copyright (C) 2026 Jose Carlos Nieto Ramos
 * @license    GPL-2.0-or-later
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

/**
 * Uninstall handler for Convoca Gateway.
 *
 * @package Convoca\Gateway
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// ─── Keep data mode ───
// Define CONVOCA_KEEP_DATA_ON_UNINSTALL in wp-config.php to preserve all data
// when uninstalling. Useful for temporary deactivation + reactivation.
// Sin esa constante, los pagos se conservan igualmente (ver más abajo).
if (
	( defined( 'CONVOCA_KEEP_DATA_ON_UNINSTALL' ) && CONVOCA_KEEP_DATA_ON_UNINSTALL )
	|| 1 === (int) get_option( 'convoca_uninstall_keep_data', 0 )
) {
	return;
}

// Clear scheduled hooks.
wp_clear_scheduled_hook( 'convoca_gateway_cleanup_pending' );
wp_clear_scheduled_hook( 'convoca_gateway_retry_notifications' );
// Estos dos son los cron vivos: el de caducidad de enlaces y el recordatorio de
// pagos sin terminar. Los dos de arriba son de versiones antiguas y se dejan para
// que una instalación que venga de ellas no se quede con un evento huérfano.
wp_clear_scheduled_hook( 'convoca_gateway_expiry_notice' );
wp_clear_scheduled_hook( 'convoca_gateway_pending_reminder' );

// Delete options.
delete_option( 'convoca_gateway_redsys_config' );
delete_option( 'convoca_gateway_db_version' );
delete_option( 'convoca_gateway_notification_retry_limit' );
delete_option( 'convoca_gateway_settings' );
// Las encontró la prueba de contrato de opciones (issue #10): la sal de firma se quedaba en la base para siempre.
delete_option( 'convoca_gateway_persistent_salt' );
delete_option( 'convoca_gateway_secret_needs_reentry' );
// Huella del sitio y arranque de la prueba: se quedaban tras desinstalar (medido en un WordPress
// limpio el 12/12/2026).
delete_option( 'convoca_gateway_site_fingerprint' );
delete_option( 'convoca_gateway_trial_start' );
// Caché del diagnóstico (Diagnostic::CACHE_KEY): el escáner no la veía porque se escribe con
// constante de clase y se quedaba en la base al desinstalar (#97).
delete_option( 'convoca_gateway_diagnostic_cache' );

// Los pagos son el libro económico y la referencia de los recibos: por defecto se conservan.
// Solo se borran si alguien lo pide expresamente, con la constante o la opción de abajo (#29).
$borrar_pagos = ( defined( 'CONVOCA_GATEWAY_DELETE_PAYMENTS_ON_UNINSTALL' ) && CONVOCA_GATEWAY_DELETE_PAYMENTS_ON_UNINSTALL )
	|| 1 === (int) get_option( 'convoca_gateway_uninstall_delete_payments', 0 );

if ( $borrar_pagos ) {
	// El contador de recibos va con los pagos: sin ellos no hay serie que continuar.
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}convoca_receipt_seq" );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'convoca_gateway_receipt_seq_%'" );
	$payments = get_posts(
		array(
			'post_type'   => 'pago',
			'numberposts' => -1,
			'post_status' => 'any',
		)
	);
	foreach ( $payments as $payment ) {
		wp_delete_post( $payment->ID, true );
	}
}

// ─── Transients con prefijo del plugin ───
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '_transient_convoca_gateway_%'
	    OR option_name LIKE '_transient_timeout_convoca_gateway_%'
	    OR option_name LIKE '_transient_convoca_notify_rt_%'
	    OR option_name LIKE '_transient_timeout_convoca_notify_rt_%'"
);
