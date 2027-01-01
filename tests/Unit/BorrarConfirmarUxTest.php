<?php
/**
 * La confirmación de borrado no desborda en móvil (#119).
 *
 * A 320 y 390 px la página medía 397 px (scroll horizontal) por la tabla `widefat` de cuatro
 * columnas. La tabla va dentro de un contenedor con scroll propio para que la página quepa.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Record_Actions;
use PHPUnit\Framework\TestCase;

final class BorrarConfirmarUxTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_caps']    = array( 'manage_options' => true, 'convoca_manage_payments' => true );
		$GLOBALS['__gw_hijos']   = array();
		$_GET                    = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_meta'], $GLOBALS['__gw_posts'], $GLOBALS['__gw_caps'], $GLOBALS['__gw_hijos'] );
		$_GET = array();
	}

	public function test_la_tabla_de_confirmacion_va_en_un_contenedor_con_scroll(): void {
		$GLOBALS['__gw_posts'][516] = 'pago';
		$GLOBALS['__gw_meta'][516]  = array(
			'_convoca_order_id'     => '260910ABCDEF',
			'_convoca_amount_cents' => 5000,
			'_convoca_status'       => 'pending',
			'_convoca_created_at'   => '2026-09-10 12:00:00',
		);

		ob_start();
		Admin_Record_Actions::render_confirm( 'pago', array( 516 ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'conv-table-scroll', $html );
		$this->assertStringContainsString( 'overflow-x:auto', $html, 'la tabla se desplaza dentro, no la página' );
		$contenedor = strpos( $html, 'conv-table-scroll' );
		$tabla      = strpos( $html, '<table class="widefat striped">' );
		$this->assertNotFalse( $contenedor );
		$this->assertNotFalse( $tabla );
		$this->assertLessThan( $tabla, $contenedor, 'el contenedor envuelve la tabla' );
	}
}
