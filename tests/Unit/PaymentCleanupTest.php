<?php
/**
 * Sin restos muertos en la ruta de pago (gateway#32).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class PaymentCleanupTest extends TestCase {

		public function test_no_queda_el_constructor_muerto_ni_su_opcion(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php' );
			$this->assertStringNotContainsString( 'build_payment_link', $src );
			$this->assertStringNotContainsString( 'convoca_gateway_payment_page_id', $src );
		}

		public function test_no_queda_la_variable_de_transaccion_sin_uso(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Payment_Handler.php' );
			$this->assertStringNotContainsString( '$outer_transaction', $src );
			$this->assertStringContainsString( 'private function render_link_payment_page( int $pago_id, string $key ): string', $src );
		}

		public function test_la_url_no_acepta_una_caducidad_que_ignora(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Pago_Cobros.php' );
			$this->assertStringContainsString( 'public static function url_de_pago( int $pago_id, string $token = \'\' ): string', $src );
			$this->assertStringContainsString( 'public static function enlace_de_pago( int $pago_id, string $token = \'\' ): string', $src );
		}
	}
}
