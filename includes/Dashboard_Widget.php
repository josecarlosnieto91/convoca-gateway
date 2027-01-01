<?php

/**
 * Convoca Gateway
 *
 * @package    Convoca\Gateway
 * @subpackage Includes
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
 * Dashboard widget for payment summaries.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Dashboard_Widget {

	public function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
		add_action( 'convoca_gateway_payment_completed', array( $this, 'flush_cache' ) );
		add_action( 'convoca_gateway_payment_refunded', array( $this, 'flush_cache' ) );
	}

	/**
	 * Register the dashboard widget.
	 */
	public function register_widget(): void {
		if ( ! current_user_can( 'convoca_view_payments' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'convoca_gateway_payment_summary',
			__( 'Resumen de Pagos Convoca', 'convoca-gateway' ),
			array( $this, 'render_widget' )
		);
	}

	/**
	 * Render the widget content.
	 */
	public function render_widget(): void {
		$data = $this->get_dashboard_data();

		// Todos los métodos que pueden acabar en `_convoca_method` (incluida la transferencia,
		// que era invisible en el widget aunque fuera el método más usado del sitio, #114).
		$metodos         = array(
			'tarjeta'       => array(
				'icon'  => '💳',
				'clase' => 'card',
			),
			'bizum'         => array(
				'icon'  => '📱',
				'clase' => 'bizum',
			),
			'transferencia' => array(
				'icon'  => '🍀',
				'clase' => 'transferencia',
			),
			'any'           => array(
				'icon'  => '🔀',
				'clase' => 'any',
			),
		);
		$pct             = static fn( string $clave ): int => (int) ( $data['methods'][ $clave . '_pct' ] ?? 0 );
		$hay_metodos_mes = 0;
		foreach ( array_keys( $metodos ) as $clave ) {
			$hay_metodos_mes += $pct( $clave );
		}

		$dias_con_pagos = array_sum( array_map( static fn( $d ) => (int) ( $d['count'] ?? 0 ), (array) ( $data['last_7_days'] ?? array() ) ) );

		?>
		<div class="conv-gateway-dashboard-widget">
			<div class="conv-gateway-stats-grid">
				<div class="conv-gateway-stat">
					<span class="conv-gateway-stat-label"><?php esc_html_e( 'Total este mes', 'convoca-gateway' ); ?></span>
					<span class="conv-gateway-stat-value"><?php echo esc_html( CPT_Pago::format_amount( $data['total_month'] ) ); ?></span>
				</div>
				<div class="conv-gateway-stat">
					<span class="conv-gateway-stat-label"><?php esc_html_e( 'Pagos hoy', 'convoca-gateway' ); ?></span>
					<span class="conv-gateway-stat-value"><?php echo esc_html( $data['count_today'] ); ?></span>
				</div>
				<div class="conv-gateway-stat">
					<span class="conv-gateway-stat-label"><?php esc_html_e( 'Pagos este mes', 'convoca-gateway' ); ?></span>
					<span class="conv-gateway-stat-value"><?php echo esc_html( $data['count_month'] ); ?></span>
				</div>
			</div>

			<div class="conv-gateway-section">
				<h3><?php esc_html_e( 'Uso de Métodos (Mes)', 'convoca-gateway' ); ?></h3>
				<?php if ( $hay_metodos_mes <= 0 ) : ?>
					<p class="conv-gateway-empty"><?php esc_html_e( 'Sin datos este mes', 'convoca-gateway' ); ?></p>
				<?php else : ?>
					<div class="conv-gateway-methods">
						<div class="conv-gateway-method-bar">
							<?php foreach ( $metodos as $clave => $metodo ) : ?>
								<div class="conv-gateway-method-fill <?php echo esc_attr( $metodo['clase'] ); ?>" style="width: <?php echo esc_attr( (string) $pct( $clave ) ); ?>%;"></div>
							<?php endforeach; ?>
						</div>
						<div class="conv-gateway-method-labels">
							<?php foreach ( $metodos as $clave => $metodo ) : ?>
								<span><?php echo esc_html( $metodo['icon'] . ' ' . $pct( $clave ) . '% ' . CPT_Pago::method_label( $clave ) ); ?></span>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<div class="conv-gateway-section">
				<h3><?php esc_html_e( 'Evolución (7 días)', 'convoca-gateway' ); ?></h3>
				<div class="conv-gateway-mini-bars">
					<?php
					$max_total = 0;
					foreach ( $data['last_7_days'] as $day ) {
						$max_total = max( $max_total, $day['total'] );
					}
					?>
					<table class="conv-gateway-chart-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Día', 'convoca-gateway' ); ?></th>
								<th><?php esc_html_e( 'Resumen', 'convoca-gateway' ); ?></th>
								<th style="text-align: right;"><?php esc_html_e( 'Total', 'convoca-gateway' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( $dias_con_pagos <= 0 ) : ?>
								<tr><td colspan="3"><?php esc_html_e( 'Sin pagos en los últimos 7 días', 'convoca-gateway' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $data['last_7_days'] as $day ) : ?>
									<?php
									$height = $max_total > 0 ? ( $day['total'] / $max_total ) * 100 : 0;
									?>
									<tr>
										<td><?php echo esc_html( $day['extra_label'] ); ?></td>
										<td>
											<?php /* translators: 1: number of payments, 2: formatted total amount */ ?>
											<div class="conv-gateway-bar-container" title="<?php echo esc_attr( sprintf( __( '%1$d pagos, %2$s', 'convoca-gateway' ), $day['count'], CPT_Pago::format_amount( $day['total'] ) ) ); ?>">
												<div class="conv-gateway-bar-fill" style="width: <?php echo esc_attr( (string) $height ); ?>%"></div>
												<span class="conv-gateway-bar-count"><?php echo esc_html( $day['count'] ); ?></span>
											</div>
										</td>
										<td style="text-align: right;"><?php echo esc_html( CPT_Pago::format_amount( $day['total'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<p class="conv-gateway-footer-links">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=conv-gateway-payments' ) ); ?>" class="button"><?php esc_html_e( 'Ver todos los pagos', 'convoca-gateway' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=conv-gateway-settings' ) ); ?>" class="button"><?php esc_html_e( 'Configuración', 'convoca-gateway' ); ?></a>
			</p>
		</div>

		<style>
			.conv-gateway-stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 20px; }
			.conv-gateway-stat { background: #f6f7f7; padding: 10px; border-radius: 4px; border-left: 4px solid #0073aa; }
			.conv-gateway-stat-label { display: block; font-size: 11px; color: #646970; white-space: nowrap; overflow: hidden; }
			.conv-gateway-stat-value { display: block; font-size: 16px; font-weight: 600; margin-top: 5px; }
			.conv-gateway-section h3 { margin: 15px 0 10px; border-bottom: 1px solid #dcdcde; padding-bottom: 5px; font-size: 13px; }
			.conv-gateway-method-bar { height: 12px; background: #dcdcde; border-radius: 6px; overflow: hidden; display: flex; margin-bottom: 5px; }
			.conv-gateway-method-fill.card { background: #0073aa; }
			.conv-gateway-method-fill.bizum { background: #46b450; }
			.conv-gateway-method-fill.transferencia { background: #8a6500; }
			.conv-gateway-method-fill.any { background: #50575e; }
			.conv-gateway-method-labels { display: flex; flex-wrap: wrap; gap: 2px 10px; font-size: 11px; }
			.conv-gateway-empty { margin: 5px 0; font-size: 11px; color: #50575e; }
			.conv-gateway-chart-table { width: 100%; border-collapse: collapse; font-size: 11px; }
			.conv-gateway-chart-table th { text-align: left; padding: 5px; background: #f6f7f7; color: #646970; }
			.conv-gateway-chart-table td { padding: 4px 5px; border-bottom: 1px solid #f0f0f1; vertical-align: middle; }
			.conv-gateway-bar-container { background: #f0f0f1; border-radius: 2px; height: 16px; position: relative; overflow: hidden; display: flex; align-items: center; }
			.conv-gateway-bar-fill { background: #0073aa; height: 100%; transition: width 0.3s ease; }
			.conv-gateway-bar-count { position: absolute; right: 5px; font-size: 9px; color: #646970; font-weight: 600; }
			.conv-gateway-footer-links { margin-top: 20px; border-top: 1px solid #dcdcde; padding-top: 15px; display: flex; gap: 10px; }
			@media (max-width: 400px) { .conv-gateway-stats-grid { grid-template-columns: 1fr; } }
		</style>
		<?php
	}

	/**
	 * Invalida el resumen al cobrar o devolver (#21).
	 *
	 * @param mixed ...$args Argumentos del hook; no se usan.
	 */
	public function flush_cache( ...$args ): void {
		delete_transient( 'convoca_gateway_dashboard_stats' );
	}

	/**
	 * Get data for the dashboard widget with caching.
	 *
	 * @return array<string, mixed>
	 */
	private function get_dashboard_data(): array {
		global $wpdb;

		$data = get_transient( 'convoca_gateway_dashboard_stats' );
		if ( false !== $data ) {
			return $data;
		}

		// Dos cosas estaban torcidas aquí (gateway#85): los cortes se calculaban en UTC y se
		// comparaban contra fechas en hora del sitio, y se filtraba por `post_date` (cuándo se creó el
		// pago) en vez de por `_convoca_paid_at` (cuándo se cobró). Un pago creado el 30 y cobrado el
		// 2 contaba en el mes anterior.
		$zona       = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$ahora      = new \DateTimeImmutable( 'now', $zona );
		$inicio_mes = $ahora->modify( 'first day of this month' )->setTime( 0, 0, 0 );
		$inicio_dia = $ahora->setTime( 0, 0, 0 );
		$posts      = $wpdb->posts;
		$postmeta   = $wpdb->postmeta;

		// `_convoca_paid_at` está guardado en hora local del sitio (`current_time( 'mysql' )`), así
		// que se compara con la misma forma: cadena local contra cadena local.
		// Los pagos demo de la pasarela externa (#124) no son ingresos: ni suman en el mes ni
		// reparten por método. Se excluyen tanto por la marca `_ceg_demo=1` como por el método
		// `demo` (los pagos antiguos traen `_convoca_method=any` con la marca).
		$paid_posts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM $posts p
             INNER JOIN $postmeta m ON m.post_id = p.ID AND m.meta_key = '_convoca_status' AND m.meta_value IN ('paid', 'partially_refunded')
             INNER JOIN $postmeta mp ON mp.post_id = p.ID AND mp.meta_key = '_convoca_paid_at' AND mp.meta_value >= %s
             WHERE p.post_type = 'pago'
               AND p.post_status = 'publish'
               AND NOT EXISTS (SELECT 1 FROM $postmeta md WHERE md.post_id = p.ID AND md.meta_key = '_ceg_demo' AND md.meta_value = '1')
               AND NOT EXISTS (SELECT 1 FROM $postmeta mm WHERE mm.post_id = p.ID AND mm.meta_key IN ('_convoca_method', '_convoca_payment_method') AND mm.meta_value = 'demo')",
				$inicio_mes->format( 'Y-m-d H:i:s' )
			)
		);

		if ( empty( $paid_posts ) ) {
			$data = array(
				'total_month' => 0,
				'count_today' => 0,
				'count_month' => 0,
				'methods'     => array(
					'tarjeta_pct'       => 0,
					'bizum_pct'         => 0,
					'transferencia_pct' => 0,
					'any_pct'           => 0,
				),
				'last_7_days' => array(),
			);
			set_transient( 'convoca_gateway_dashboard_stats', $data, 300 );
			return $data;
		}

		update_meta_cache( 'post', $paid_posts );

		$total_month   = 0;
		$count_today   = 0;
		$count_month   = 0;
		$methods_count = array(
			'tarjeta'       => 0,
			'bizum'         => 0,
			'transferencia' => 0,
			'any'           => 0,
		);

		foreach ( $paid_posts as $pid ) {
			// Doble cierre: la consulta ya excluye la demo, pero algunos dobles de prueba y
			// cachés antiguas pueden colar filas; el filtro de verdad se hace aquí.
			if ( CPT_Pago::is_demo( (int) $pid ) ) {
				continue;
			}

			$importe      = (int) get_post_meta( $pid, '_convoca_amount_cents', true );
			$devuelto     = (int) get_post_meta( $pid, '_convoca_refunded_cents', true );
			$total_month += max( 0, $importe - $devuelto );
			++$count_month;
			$method = get_post_meta( $pid, '_convoca_method', true );
			if ( isset( $methods_count[ $method ] ) ) {
				++$methods_count[ $method ];
			}

			$paid_at = (string) get_post_meta( $pid, '_convoca_paid_at', true );
			// Comparación de cadenas locales: `paid_at` y el corte están en la misma forma.
			if ( '' !== $paid_at && $paid_at >= $inicio_dia->format( 'Y-m-d H:i:s' ) ) {
				++$count_today;
			}
		}

		$total_methods = array_sum( $methods_count );
		$methods_pct   = array();
		foreach ( array_keys( $methods_count ) as $metodo ) {
			$methods_pct[ $metodo . '_pct' ] = $total_methods > 0 ? (int) round( ( $methods_count[ $metodo ] / $total_methods ) * 100 ) : 0;
		}

		// Los últimos siete días, por fecha de **cobro** y en la zona del sitio.
		$inicio_semana = $inicio_dia->modify( '-6 days' );
		$manana        = $inicio_dia->modify( '+1 day' );

		$day_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(mp.meta_value) AS day,
                    COUNT(*) AS cnt,
                    COALESCE(SUM(GREATEST(CAST(ma.meta_value AS SIGNED) - COALESCE(CAST(mr.meta_value AS SIGNED), 0), 0)), 0) AS total
             FROM $posts p
             INNER JOIN $postmeta ms ON ms.post_id = p.ID AND ms.meta_key = '_convoca_status' AND ms.meta_value IN ('paid', 'partially_refunded')
             INNER JOIN $postmeta mp ON mp.post_id = p.ID AND mp.meta_key = '_convoca_paid_at'
             INNER JOIN $postmeta ma ON ma.post_id = p.ID AND ma.meta_key = '_convoca_amount_cents'
             LEFT JOIN $postmeta mr ON mr.post_id = p.ID AND mr.meta_key = '_convoca_refunded_cents'
             WHERE p.post_type = 'pago'
               AND p.post_status = 'publish'
               AND mp.meta_value >= %s
               AND mp.meta_value < %s
               AND NOT EXISTS (SELECT 1 FROM $postmeta md WHERE md.post_id = p.ID AND md.meta_key = '_ceg_demo' AND md.meta_value = '1')
               AND NOT EXISTS (SELECT 1 FROM $postmeta mm WHERE mm.post_id = p.ID AND mm.meta_key IN ('_convoca_method', '_convoca_payment_method') AND mm.meta_value = 'demo')
             GROUP BY DATE(mp.meta_value)
             ORDER BY day ASC",
				$inicio_semana->format( 'Y-m-d H:i:s' ),
				$manana->format( 'Y-m-d H:i:s' )
			)
		);

		$day_map = array();
		foreach ( $day_rows as $row ) {
			$day_map[ $row->day ] = array(
				'count' => (int) $row->cnt,
				'total' => (int) $row->total,
			);
		}

		$last_7_days = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$dia           = $inicio_dia->modify( "-{$i} days" );
			$key           = $dia->format( 'Y-m-d' );
			$last_7_days[] = array(
				'label'       => $dia->format( 'd M' ),
				'extra_label' => ucfirst( $dia->format( 'D d' ) ),
				'count'       => $day_map[ $key ]['count'] ?? 0,
				'total'       => $day_map[ $key ]['total'] ?? 0,
			);
		}

		$data = array(
			'total_month' => $total_month,
			'count_today' => $count_today,
			'count_month' => $count_month,
			'methods'     => $methods_pct,
			'last_7_days' => $last_7_days,
		);

		set_transient( 'convoca_gateway_dashboard_stats', $data, HOUR_IN_SECONDS );

		return $data;
	}
}
