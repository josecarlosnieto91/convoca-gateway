<?php

/**
 * Convoca Gateway — filtro de fechas del historial de pagos.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Traduce `from_date`/`to_date` a una condición de `meta_query` (#24).
 */
final class Payment_Date_Filter {

	/**
	 * Condición para `_convoca_created_at`, o null si no hay rango válido.
	 *
	 * @param array<string, mixed> $get Datos de la petición.
	 * @return array<string, mixed>|null
	 */
	public static function meta( array $get ): ?array {
		$desde = self::fecha( $get['from_date'] ?? '' );
		$hasta = self::fecha( $get['to_date'] ?? '' );

		if ( ( null === $desde && null === $hasta ) || false === $desde || false === $hasta ) {
			return null;
		}

		if ( null !== $desde && null !== $hasta ) {
			return array(
				'key'     => '_convoca_created_at',
				'value'   => array( $desde . ' 00:00:00', $hasta . ' 23:59:59' ),
				'compare' => 'BETWEEN',
				'type'    => 'DATETIME',
			);
		}

		$desde_texto = null !== $desde;

		return array(
			'key'     => '_convoca_created_at',
			'value'   => ( $desde_texto ? $desde : $hasta ) . ( $desde_texto ? ' 00:00:00' : ' 23:59:59' ),
			'compare' => $desde_texto ? '>=' : '<=',
			'type'    => 'DATETIME',
		);
	}

	/**
	 * Fecha `Y-m-d` válida, null si viene vacía o false si está mal.
	 *
	 * @param mixed $raw Valor recibido.
	 * @return string|null|false
	 */
	private static function fecha( $raw ): string|null|false {
		$fecha = trim( (string) $raw );
		if ( '' === $fecha ) {
			return null;
		}

		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $fecha );

		return ( false !== $dt && $dt->format( 'Y-m-d' ) === $fecha ) ? $fecha : false;
	}
}
