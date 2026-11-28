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
 * CSV Exporter for Payments.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CSV_Exporter {


	/**
	 * Export payments to CSV.
	 *
	 * @param array<string, mixed> $args Filter arguments for WP_Query.
	 */
	public static function export( array $args ): void {
		if ( ! current_user_can( 'convoca_view_payments' ) ) {
			wp_die(
				esc_html__( 'No tienes permisos suficientes para exportar el historial de pagos.', 'convoca-gateway' ),
				esc_html__( 'Acceso Denegado', 'convoca-gateway' ),
				array( 'back_link' => true )
			);
		}

		$args['posts_per_page'] = 5000;
		$args['paged']          = 1;
		$args['no_found_rows']  = true;

		$filename = 'pagos-convoca-' . current_time( 'Y-m-d-His' ) . '.csv';

		// La ceremonia —cabeceras, BOM, separador y la protección contra fórmulas— vive en un solo sitio
		// del núcleo (issue convoca-core#16). Aquí estaba copiada a mano y **más corta** que el ayudante
		// del ecosistema: cubría `= + - @` pero no el tabulador, el retorno de carro ni el `;`, que sí
		// están en `Utils::escape_csv_field()`. Un solo sitio donde se decide qué es peligroso.
		\Convoca\Core\Utils::stream_csv(
			$filename,
			array(
				__( 'ID', 'convoca-gateway' ),
				__( 'ID Pedido', 'convoca-gateway' ),
				__( 'Importe (€)', 'convoca-gateway' ),
				__( 'Método', 'convoca-gateway' ),
				__( 'Estado', 'convoca-gateway' ),
				__( 'Origen', 'convoca-gateway' ),
				__( 'Email Usuario', 'convoca-gateway' ),
				__( 'Fecha Creación', 'convoca-gateway' ),
				__( 'Fecha Pago', 'convoca-gateway' ),
				__( 'Importe devuelto (€)', 'convoca-gateway' ),
				__( 'Nº recibo', 'convoca-gateway' ),
				__( 'NIF', 'convoca-gateway' ),
			),
			self::filas_todas( $args )
		);

		exit;
	}

	/**
	 * Las filas del CSV, de una en una y ya formateadas.
	 *
	 * @param array<int, \WP_Post> $payments Pagos ya consultados (WP_Post).
	 * @return iterable<int, array<int, mixed>>
	 */
	public static function filas( array $payments ): iterable {
		foreach ( $payments as $post ) {
			yield self::fila( $post );
		}
	}

	/**
	 * Recorre TODOS los pagos del filtro, por lotes de 5.000 (#24).
	 *
	 * @param array<string, mixed> $args Argumentos de WP_Query.
	 * @return iterable<int, array<int, mixed>>
	 */
	public static function filas_todas( array $args ): iterable {
		$page = 1;
		do {
			$args['paged'] = $page;
			$query         = new \WP_Query( $args );
			$posts         = (array) $query->posts;
			foreach ( $posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					yield self::fila( $post );
				}
			}
			++$page;
		} while ( count( $posts ) === 5000 );
	}

	/**
	 * Una fila del CSV.
	 *
	 * @param \WP_Post $post Pago.
	 * @return array<int, mixed>
	 */
	private static function fila( \WP_Post $post ): array {
		$meta = CPT_Pago::get_meta( $post->ID );

		return array(
			$post->ID,
			$meta['order_id'],
			number_format( $meta['amount_cents'] / 100, 2, ',', '.' ),
			ucfirst( $meta['method'] ),
			CPT_Pago::status()[ $meta['status'] ] ?? $meta['status'],
			CPT_Pago::origin_label( $meta['origin'] ),
			self::email_del_pago( $post->ID, (string) $meta['origin'], (int) $meta['origin_id'] ),
			$meta['created_at'],
			$meta['paid_at'] ?: '—',
			number_format( (int) get_post_meta( $post->ID, '_convoca_refunded_cents', true ) / 100, 2, ',', '.' ),
			(string) get_post_meta( $post->ID, '_convoca_receipt_number', true ) ?: '—',
			(string) get_post_meta( $post->ID, '_convoca_payer_nif', true ) ?: '—',
		);
	}

	/**
	 * Correo del pago: el del pagador manda; si no, el del alta/inscripción (#24).
	 */
	public static function email_del_pago( int $pago_id, string $origin, int $origin_id ): string {
		$email = (string) get_post_meta( $pago_id, '_convoca_payer_email', true );
		if ( '' !== $email ) {
			return $email;
		}

		return self::get_user_email( $origin, $origin_id );
	}

	/**
	 * Get user email based on origin.
	 */
	public static function get_user_email( string $origin, int $origin_id ): string {
		if ( ! $origin_id ) {
			return '—';
		}

		switch ( $origin ) {
			case 'enroll':
				return (string) get_post_meta( $origin_id, '_convoca_email', true );
			case 'members':
				return (string) get_post_meta( $origin_id, '_convoca_email', true );
			default:
				return '—';
		}
	}

	/**
	 * Format origin label.
	 */
	public static function format_origin( string $origin ): string {
		return CPT_Pago::origin_label( $origin );
	}
}
