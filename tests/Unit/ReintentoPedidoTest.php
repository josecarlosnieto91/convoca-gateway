<?php
/**
 * Un reintento tras un KO va al TPV con un pedido nuevo.
 *
 * Redsys no admite repetir el número de pedido de un intento anterior (SIS0051): «Reintentar pago»
 * reenviaba el mismo y quien pagaba se quedaba sin forma de pagar (gateway#71).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Core\Logger;
use Convoca\Gateway\CPT_Pago;
use PHPUnit\Framework\TestCase;

final class ReintentoPedidoTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_meta'] = array();
		Logger::$escritos     = array();

		if ( ! defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			define( 'CONVOCA_GATEWAY_SECRET_KEY', base64_encode( str_repeat( 'A', 24 ) ) );
		}
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_meta'] = array();
		Logger::$escritos     = array();

		parent::tearDown();
	}

	/**
	 * Pago con pedido y estado.
	 *
	 * @param int    $id     Identificador.
	 * @param string $estado Estado.
	 * @param string $pedido Pedido.
	 * @return int
	 */
	private function pago( int $id, string $estado, string $pedido = 'PED-ORIGINAL' ): int {
		$GLOBALS['__gw_meta'][ $id ] = array(
			'_convoca_status'   => $estado,
			'_convoca_order_id' => $pedido,
		);

		return $id;
	}

	/**
	 * Meta del pago.
	 *
	 * @param int    $id  Pago.
	 * @param string $key Clave.
	 * @return mixed
	 */
	private function meta( int $id, string $key ) {
		return $GLOBALS['__gw_meta'][ $id ][ $key ] ?? null;
	}

	/**
	 * Mientras el pago no ha fallado, se usa el pedido que ya tiene.
	 */
	public function test_un_pago_pendiente_conserva_su_pedido(): void {
		$id = $this->pago( 1301, 'pending' );

		$this->assertSame( 'PED-ORIGINAL', CPT_Pago::pedido_para_cobrar( $id ) );
		$this->assertSame( 'PED-ORIGINAL', $this->meta( $id, '_convoca_order_id' ) );
		$this->assertSame( 'pending', $this->meta( $id, '_convoca_status' ) );
	}

	/**
	 * Tras un KO, el pedido cambia: el anterior ya lo rechazó el TPV.
	 */
	public function test_tras_un_ko_el_pedido_es_nuevo(): void {
		$id = $this->pago( 1302, 'failed' );

		$nuevo = CPT_Pago::pedido_para_cobrar( $id );

		$this->assertNotSame( 'PED-ORIGINAL', $nuevo, 'el mismo pedido lo rechaza Redsys como repetido' );
		$this->assertNotSame( '', $nuevo );
		$this->assertSame( $nuevo, $this->meta( $id, '_convoca_order_id' ) );
	}

	/**
	 * Y el anterior queda en el histórico: no se pierde la traza del primer intento.
	 */
	public function test_el_pedido_anterior_queda_en_el_historico(): void {
		$id = $this->pago( 1303, 'failed' );

		CPT_Pago::pedido_para_cobrar( $id );

		$this->assertSame( array( 'PED-ORIGINAL' ), $this->meta( $id, '_convoca_order_id_history' ) );
	}

	/**
	 * El pago vuelve a pendiente, o la notificación del intento nuevo no se procesaría.
	 */
	public function test_el_pago_vuelve_a_pendiente(): void {
		$id = $this->pago( 1304, 'failed' );

		CPT_Pago::pedido_para_cobrar( $id );

		$this->assertSame( 'pending', $this->meta( $id, '_convoca_status' ) );
	}

	/**
	 * Dos reintentos seguidos dejan los dos pedidos en el histórico.
	 */
	public function test_dos_reintentos_acumulan_el_historico(): void {
		$id = $this->pago( 1305, 'failed' );

		$primero = CPT_Pago::pedido_para_cobrar( $id );

		// El segundo intento también falla y se vuelve a reintentar.
		$GLOBALS['__gw_meta'][ $id ]['_convoca_status'] = 'failed';
		$segundo = CPT_Pago::pedido_para_cobrar( $id );

		$this->assertSame( array( 'PED-ORIGINAL', $primero ), $this->meta( $id, '_convoca_order_id_history' ) );
		$this->assertNotSame( $primero, $segundo );
	}

	/**
	 * Un pago cobrado no se toca: su pedido es el que consta en el TPV.
	 */
	public function test_un_pago_cobrado_conserva_su_pedido(): void {
		$id = $this->pago( 1306, 'paid' );

		$this->assertSame( 'PED-ORIGINAL', CPT_Pago::pedido_para_cobrar( $id ) );
		$this->assertNull( $this->meta( $id, '_convoca_order_id_history' ) );
	}
}
