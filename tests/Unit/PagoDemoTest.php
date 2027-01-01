<?php
/**
 * Pago demo de la pasarela externa (convoca-gateway#124, traspaso de ext-gateway#27).
 *
 * - El método se lee como `demo` aunque el alta lo dejara en `any`.
 * - `Receipt_Generator` no gasta serie oficial ni asigna URL de recibo a un pago demo.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CPT_Pago;
use Convoca\Gateway\Receipt_Generator;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php';
require_once dirname( __DIR__, 2 ) . '/includes/Receipt_Generator.php';

class PagoDemoTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_sql']     = array();
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_get_var'] = null;
	}

	// ── método coherente ─────────────────────────────────────────────────────────────────

	public function test_un_pago_con_marca_demo_y_metodo_any_se_lee_como_demo(): void {
		// Lo que dejaba `create_payment()` antes de que ext-gateway escribiera `demo`.
		$GLOBALS['__gw_meta'][801] = array(
			'_ceg_demo'       => '1',
			'_convoca_method' => 'any',
		);

		$this->assertTrue( CPT_Pago::is_demo( 801 ), 'la marca de demo identifica el pago' );
		$meta = CPT_Pago::get_meta( 801 );
		$this->assertSame( 'demo', $meta['method'], 'el método del pago demo se lee como demo, no como any' );
		$this->assertSame( 'Demo', CPT_Pago::method_label( $meta['method'] ), 'la etiqueta visible es Demo' );
	}

	public function test_el_metodo_demo_solo_ya_identifica_el_pago(): void {
		$GLOBALS['__gw_meta'][802] = array(
			'_convoca_method' => 'demo',
		);

		$this->assertTrue( CPT_Pago::is_demo( 802 ) );
		$this->assertSame( 'demo', CPT_Pago::get_meta( 802 )['method'] );
	}

	public function test_el_metodo_antiguo_de_pago_demo_tambien_cuenta(): void {
		$GLOBALS['__gw_meta'][803] = array(
			'_convoca_payment_method' => 'demo',
			'_convoca_method'         => 'any',
		);

		$this->assertTrue( CPT_Pago::is_demo( 803 ), 'los pagos de ext-gateway 1.0.9 traen la señal antigua' );
		$this->assertSame( 'demo', CPT_Pago::get_meta( 803 )['method'] );
	}

	public function test_un_pago_real_conserva_su_metodo(): void {
		$GLOBALS['__gw_meta'][804] = array(
			'_convoca_method' => 'tarjeta',
		);

		$this->assertFalse( CPT_Pago::is_demo( 804 ) );
		$meta = CPT_Pago::get_meta( 804 );
		$this->assertSame( 'tarjeta', $meta['method'] );
		$this->assertSame( 'Tarjeta', CPT_Pago::method_label( $meta['method'] ) );
	}

	// ── recibo ───────────────────────────────────────────────────────────────────────────

	public function test_un_pago_demo_no_consume_numero_ni_recibe_url_de_recibo(): void {
		$GLOBALS['__gw_posts'][811] = 'pago';
		$GLOBALS['__gw_meta'][811]  = array(
			'_ceg_demo'       => '1',
			'_convoca_method' => 'any',
			'_convoca_status' => 'paid',
		);
		$GLOBALS['__gw_get_var']    = 5;

		Receipt_Generator::maybe_generate( 811 );

		$this->assertArrayNotHasKey( '_convoca_receipt_number', $GLOBALS['__gw_meta'][811], 'no se le asigna número de recibo' );
		$this->assertArrayNotHasKey( '_convoca_receipt_pdf', $GLOBALS['__gw_meta'][811], 'no se le asigna URL de recibo' );
		$this->assertSame( array(), $GLOBALS['__gw_sql'], 'no se reserva secuencia en la serie real' );
	}

	public function test_assign_number_directo_en_un_pago_demo_no_gasta_la_serie(): void {
		$GLOBALS['__gw_meta'][812] = array(
			'_convoca_method' => 'demo',
		);

		$this->assertSame( 'demo', Receipt_Generator::assign_number( 812 ) );
		$this->assertSame( array(), $GLOBALS['__gw_sql'], 'no se reserva secuencia en la serie real' );
		$this->assertArrayNotHasKey( '_convoca_receipt_number', $GLOBALS['__gw_meta'][812] );
	}

	public function test_un_pago_real_sigue_recibiendo_su_numero_y_url(): void {
		$GLOBALS['__gw_posts'][813] = 'pago';
		$GLOBALS['__gw_meta'][813]  = array(
			'_convoca_method' => 'tarjeta',
			'_convoca_status' => 'paid',
		);
		$GLOBALS['__gw_get_var']    = 1;

		Receipt_Generator::maybe_generate( 813 );

		$this->assertSame( gmdate( 'Y' ) . '-001', $GLOBALS['__gw_meta'][813]['_convoca_receipt_number'] );
		$this->assertStringContainsString( 'convoca_gateway_recibo=1', $GLOBALS['__gw_meta'][813]['_convoca_receipt_pdf'] );
		$this->assertNotEmpty( $GLOBALS['__gw_sql'], 'el pago real sí reserva secuencia' );
	}
}
