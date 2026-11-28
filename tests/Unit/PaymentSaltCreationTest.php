<?php
/**
 * La creación de la sal de la pasarela es atómica (gateway#33).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class PaymentSaltCreationTest extends TestCase {

		protected function setUp(): void {
			require_once dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php';
			$GLOBALS['__gw_options'] = array();
		}

		public function test_la_primera_creacion_devuelve_lo_que_queda_guardado(): void {
			$salt = \Convoca\Gateway\CPT_Pago::persistent_salt();
			$this->assertNotSame( '', $salt );
			$this->assertSame( $salt, $GLOBALS['__gw_options']['convoca_gateway_persistent_salt'] );
			$this->assertSame( $salt, \Convoca\Gateway\CPT_Pago::persistent_salt() );
		}

		public function test_no_sobrescribe_una_sal_existente(): void {
			$GLOBALS['__gw_options']['convoca_gateway_persistent_salt'] = 'sal-ganadora';
			$this->assertSame( 'sal-ganadora', \Convoca\Gateway\CPT_Pago::persistent_salt() );
		}

		public function test_la_creacion_usa_add_option_y_no_update_option(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php' );
			$this->assertStringContainsString( 'add_option( $key, $candidate, \'\', false )', $src );
			$this->assertStringNotContainsString( "update_option( 'convoca_gateway_persistent_salt'", $src );
		}
	}
}
