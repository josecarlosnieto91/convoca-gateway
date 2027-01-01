<?php
/**
 * «Confirmar pago manual» solo desde un pago que espera cobro.
 *
 * El botón aparecía en todo lo que no estuviera `paid` —reembolsado, parcialmente reembolsado,
 * fallido— y el manejador no miraba el estado: un pago devuelto volvía a quedar como cobrado, con
 * `_convoca_refunded_cents` intacto, y los hooks de pago completado se disparaban otra vez
 * (gateway#76).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Payments;
use Convoca\Gateway\Admin_Payments_Detail;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PagoManualTest extends TestCase {

	/**
	 * Pago de prueba.
	 *
	 * @param int    $id     Identificador.
	 * @param string $estado Estado.
	 * @param array  $extra  Meta adicional.
	 * @return int
	 */
	private function pago( int $id, string $estado, array $extra = array() ): int {
		$GLOBALS['__gw_meta'][ $id ] = array_merge(
			array(
				'_convoca_status'         => $estado,
				'_convoca_origin'         => 'enlace',
				'_convoca_origin_id'      => '0',
				'_convoca_amount_cents'   => 2500,
				'_convoca_product_desc'   => 'Cuota anual',
			),
			$extra
		);

		return $id;
	}

	/**
	 * Llama al manejador privado.
	 *
	 * @param int $id Pago.
	 * @return mixed
	 */
	private function marcar( int $id ) {
		$GLOBALS['__gw_actions'] = array();

		$metodo = new ReflectionMethod( Admin_Payments::class, 'handle_manual_paid' );

		return $metodo->invoke( new Admin_Payments(), $id );
	}

	/**
	 * Estado actual del pago.
	 *
	 * @param int $id Pago.
	 * @return string
	 */
	private function estado( int $id ): string {
		return (string) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_status'] ?? '' );
	}

	/**
	 * Desde pendiente, sí.
	 */
	public function test_desde_pendiente_marca_pagado(): void {
		$id = $this->pago( 901, 'pending' );

		$this->assertTrue( $this->marcar( $id ) );
		$this->assertSame( 'paid', $this->estado( $id ) );
	}

	/**
	 * Desde fallido, también: es un pago que no llegó a cobrarse.
	 */
	public function test_desde_fallido_marca_pagado(): void {
		$id = $this->pago( 902, 'failed' );

		$this->assertTrue( $this->marcar( $id ) );
		$this->assertSame( 'paid', $this->estado( $id ) );
	}

	/**
	 * Desde reembolsado, no. Y la devolución sigue constando.
	 */
	public function test_desde_reembolsado_no_hace_nada(): void {
		$id = $this->pago( 903, 'refunded', array( '_convoca_refunded_cents' => 2500 ) );

		$resultado = $this->marcar( $id );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'refunded', $this->estado( $id ), 'un pago devuelto no se puede des-devolver con un clic' );
		$this->assertSame( 2500, $GLOBALS['__gw_meta'][ $id ]['_convoca_refunded_cents'] );
	}

	/**
	 * Desde parcialmente reembolsado, tampoco.
	 */
	public function test_desde_parcialmente_reembolsado_no_hace_nada(): void {
		$id = $this->pago( 904, 'partially_refunded', array( '_convoca_refunded_cents' => 1000 ) );

		$this->assertInstanceOf( \WP_Error::class, $this->marcar( $id ) );
		$this->assertSame( 'partially_refunded', $this->estado( $id ) );
	}

	/**
	 * Y en uno ya cobrado no se vuelven a disparar los hooks.
	 */
	public function test_en_uno_ya_pagado_no_repite_los_hooks(): void {
		$id = $this->pago( 905, 'paid' );

		$resultado = $this->marcar( $id );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( array(), $GLOBALS['__gw_actions'], 'los hooks de pago completado se disparan una vez' );
	}

	/**
	 * El botón no se pinta en un reembolsado.
	 */
	public function test_el_boton_no_aparece_en_un_reembolsado(): void {
		$metodo = new ReflectionMethod( Admin_Payments_Detail::class, 'accion_estado' );

		$detalle = new Admin_Payments_Detail();

		$reembolsado = (string) $metodo->invoke( $detalle, 906, false, false );
		$pendiente   = (string) $metodo->invoke( $detalle, 907, false, true );

		$this->assertStringNotContainsString( 'convoca_gateway_mark_paid', $reembolsado );
		$this->assertStringContainsString( 'convoca_gateway_mark_paid', $pendiente );
	}

	/**
	 * Un pago reembolsado no ofrece «Devolver 0,00 € por el TPV» (#105).
	 */
	public function test_un_pago_reembolsado_no_ofrece_devolver(): void {
		$id = $this->pago( 908, 'refunded', array( '_convoca_refunded_cents' => 2500 ) );

		$metodo = new ReflectionMethod( Admin_Payments_Detail::class, 'accion_estado' );
		$html   = (string) $metodo->invoke( new Admin_Payments_Detail(), $id, false, false );

		$this->assertStringNotContainsString( 'convoca_gateway_refund_payment', $html, 'un pago ya devuelto no tiene saldo que devolver' );
		$this->assertStringNotContainsString( '0,00', $html );
	}

	/**
	 * Un pago pagado sí ofrece la devolución, con el importe una sola vez en euros (#105).
	 */
	public function test_un_pago_pagado_ofrece_devolver_su_importe(): void {
		$id = $this->pago( 909, 'paid' );

		$metodo = new ReflectionMethod( Admin_Payments_Detail::class, 'accion_estado' );
		$html   = (string) $metodo->invoke( new Admin_Payments_Detail(), $id, true, false );

		$this->assertStringContainsString( 'convoca_gateway_refund_payment', $html );
		$this->assertStringContainsString( 'Devolver 25,00 € por el TPV', $html, 'el importe llega con un solo €' );
		$this->assertStringNotContainsString( '€ €', $html );
	}
}
