<?php
/**
 * La renovación por token no puede cobrar dos veces.
 *
 * Auditoría 2026-12 (gateway#64): un timeout de Redsys con el cargo ya ejecutado dejaba el
 * pago en `pending`; el cron de Members reintentaba y `crear_pago` generaba otro `order_id`.
 * Ahora un intento en duda bloquea el alta de otro pago.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Pago_Cobros;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php';
require_once dirname( __DIR__, 2 ) . '/includes/Pago_Cobros.php';

class RenovacionEnDudaTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']      = array();
		$GLOBALS['__gw_posts']     = array();
		$GLOBALS['__gw_inserted']  = array();
		$GLOBALS['__gw_hijos']     = array();
		$GLOBALS['__gw_options']   = array( 'convoca_gateway_settings' => array() );
		$GLOBALS['__gw_get_var']   = 'TOKEN-123';
		$GLOBALS['__gw_sql']       = array();
		$GLOBALS['__gw_logs']      = array();
	}

	public function test_un_intento_en_duda_bloquea_otro_cargo(): void {
		// Socio existente y un pago en duda que el get_posts doble devuelve.
		$GLOBALS['__gw_meta'][5]  = array( '_convoca_origin' => 'members' );
		$GLOBALS['__gw_hijos']    = array( 900 );

		$r = Pago_Cobros::renovar_socio( 5, 3000, 'Cuota anual' );

		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'charge_unknown', $r->get_error_code() );
		$this->assertStringContainsString( '900', $r->get_error_message() );
		$this->assertSame( array(), $GLOBALS['__gw_inserted'], 'no se crea otro pago' );
	}

	public function test_un_error_de_red_marca_el_pago_en_duda(): void {
		// Sin intento previo, el cargo falla por red (el doble de wp_remote_post devuelve WP_Error).
		$GLOBALS['__gw_meta'][5] = array( '_convoca_origin' => 'members' );

		$r = Pago_Cobros::renovar_socio( 5, 3000, 'Cuota anual' );

		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'charge_unknown', $r->get_error_code(), 'un fallo de red no es un «no cobrado»' );

		$marcados = array();
		foreach ( $GLOBALS['__gw_meta'] as $pago_id => $meta ) {
			if ( isset( $meta['_convoca_charge_unknown'] ) ) {
				$marcados[] = $pago_id;
			}
		}
		$this->assertCount( 1, $marcados, 'el pago creado queda marcado para reconciliar' );
	}
}
