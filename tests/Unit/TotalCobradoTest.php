<?php
/**
 * «Total» en el PDF es lo cobrado, no todo lo que hay en la tabla.
 *
 * Sumaba todos los estados y también las plantillas de enlace: un informe con dos pagos pendientes y
 * una plantilla decía que se había cobrado dinero que nunca entró (gateway#82).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\PDF_Exporter;
use PHPUnit\Framework\TestCase;

final class TotalCobradoTest extends TestCase {

	/**
	 * Importe cobrado según estado y devolución.
	 */
	public function test_lo_que_cuenta_como_cobrado(): void {
		$casos = array(
			'pagado'                  => array( 'paid', 5000, 0, 5000 ),
			'devuelto en parte'       => array( 'partially_refunded', 5000, 2000, 3000 ),
			'devuelto del todo'       => array( 'refunded', 5000, 5000, 0 ),
			'pendiente'               => array( 'pending', 5000, 0, 0 ),
			'fallido'                 => array( 'failed', 5000, 0, 0 ),
			'devuelto más que cobrado' => array( 'paid', 1000, 2000, 0 ),
		);

		foreach ( $casos as $nombre => $caso ) {
			list( $estado, $importe, $devuelto, $esperado ) = $caso;

			$this->assertSame(
				$esperado,
				PDF_Exporter::importe_cobrado(
					array(
						'status'         => $estado,
						'amount_cents'   => $importe,
						'refunded_cents' => $devuelto,
					)
				),
				$nombre
			);
		}
	}

	/**
	 * Una plantilla de enlace no suma nunca, aunque su estado sea `pending` como el de un pago real.
	 */
	public function test_una_plantilla_no_suma(): void {
		$this->assertSame(
			0,
			PDF_Exporter::importe_cobrado(
				array(
					'status'       => 'pending',
					'origin'       => 'link_payment',
					'amount_cents' => 10000,
				)
			)
		);
	}

	/**
	 * Un pago demo es una prueba de pasarela: no es dinero cobrado (#126).
	 */
	public function test_un_pago_demo_no_suma(): void {
		// Señal por método demo en la meta.
		$this->assertSame(
			0,
			PDF_Exporter::importe_cobrado(
				array(
					'status'       => 'paid',
					'method'       => 'demo',
					'amount_cents' => 3000,
				)
			),
			'el método demo no suma aunque el estado sea paid'
		);

		// Señal por marca _ceg_demo=1 con el método leído como any: manda el ID del pago.
		$GLOBALS['__gw_meta'][900]['_ceg_demo'] = '1';
		$this->assertSame(
			0,
			PDF_Exporter::importe_cobrado(
				array(
					'status'       => 'paid',
					'method'       => 'any',
					'amount_cents' => 3000,
				),
				900
			),
			'un pago con _ceg_demo=1 no suma'
		);
		unset( $GLOBALS['__gw_meta'][900] );

		// El mismo pago sin la marca sí suma: la guarda es la del demo, no un apagado general.
		$this->assertSame(
			3000,
			PDF_Exporter::importe_cobrado(
				array(
					'status'       => 'paid',
					'method'       => 'any',
					'amount_cents' => 3000,
				),
				901
			)
		);
	}
}
