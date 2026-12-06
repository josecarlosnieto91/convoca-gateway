<?php
namespace Convoca\Gateway\Tests {
	use Convoca\Gateway\Payment_Handler;
	use PHPUnit\Framework\TestCase;

	class PagoAnonimoTest extends TestCase {
		protected function setUp(): void {
			$GLOBALS['__gw_meta'] = array();
			$GLOBALS['__gw_options'] = array( 'convoca_gateway_settings' => array( 'iban' => 'ES9121000418450200051332' ) );
			$GLOBALS['__gw_rate_ok'] = true;
			$GLOBALS['__gw_rate_calls'] = array();
			$GLOBALS['__gw_inserted'] = array();
			$_POST = array();
		}

		protected function tearDown(): void {
			unset( $GLOBALS['__gw_rate_ok'] );
		}

		private function privado( string $metodo ) {
			$ref = new \ReflectionMethod( Payment_Handler::class, $metodo );
			$h = ( new \ReflectionClass( Payment_Handler::class ) )->newInstanceWithoutConstructor();
			return $ref->invoke( $h );
		}

		public function test_el_formulario_manual_limita_los_pagos_anonimos(): void {
			$GLOBALS['__gw_rate_ok'] = false;
			$_POST = array( 'amount' => '10', 'description' => 'x', 'email' => 'ajeno@example.com', 'method' => 'tarjeta' );

			$html = $this->privado( 'handle_manual_payment_submission' );

			$this->assertStringContainsString( 'Demasiadas solicitudes', $html );
			$this->assertSame( array(), $GLOBALS['__gw_inserted'] ?? array(), 'no se crea el pago' );
			$this->assertSame( 'gateway_pago_anonimo', $GLOBALS['__gw_rate_calls'][0][0] ?? '' );
		}
	}
}
