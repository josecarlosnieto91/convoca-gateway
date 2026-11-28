<?php
/**
 * La devolución se inicia por POST y dice el importe (gateway#23).
 */

namespace Convoca\Gateway\Tests {
	use Convoca\Gateway\Admin_Payments;
	use PHPUnit\Framework\TestCase;

	class RefundInitiationTest extends TestCase {

		protected function setUp(): void {
			$GLOBALS['__gw_meta']  = array();
			$GLOBALS['__gw_posts'] = array();
		}

		public function test_el_listado_usa_formulario_post_y_dice_el_importe(): void {
			$GLOBALS['__gw_posts'][501] = 'pago';
			$GLOBALS['__gw_meta'][501]  = array(
				'_convoca_status'       => 'paid',
				'_convoca_amount_cents' => 5000,
			);

			$html = ( new Admin_Payments() )->column_refund( (object) array( 'ID' => 501 ) );

			$this->assertStringContainsString( '<form method="post"', $html );
			$this->assertStringContainsString( 'name="action" value="convoca_gateway_refund"', $html );
			$this->assertStringContainsString( 'name="pago" value="501"', $html );
			$this->assertStringContainsString( '50,00', $html );
			$this->assertStringContainsString( 'por el TPV', $html );
			$this->assertStringNotContainsString( '<a href=', $html, 'Una operación irreversible no va por enlace GET' );
		}

		public function test_el_detalle_dice_devolver_por_el_tpv_y_el_importe(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Admin_Payments_Detail.php' );
			$this->assertStringContainsString( "Devolver %s € por el TPV", $src );
			$this->assertStringContainsString( "¿Devolver %s € por el TPV? No se puede deshacer.", $src );
			$this->assertStringNotContainsString( 'Marcar como Reembolsado', $src );
		}

		public function test_el_handler_lee_el_pago_del_post(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Admin_Payments.php' );
			$this->assertStringContainsString( "isset( \$_POST['pago'] )", $src );
			$this->assertStringNotContainsString( "isset( \$_GET['pago'] )", $src );
		}
	}
}
