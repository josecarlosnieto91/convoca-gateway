<?php
/**
 * La página de éxito solo promete el correo que realmente se envía (gateway#28).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class ConfirmationTextTest extends TestCase {

		protected function setUp(): void {
			foreach ( array( 'CPT_Pago', 'Redsys_Client', 'Receipt_Generator', 'Payment_Handler', 'Email_Notifications' ) as $clase ) {
				require_once dirname( __DIR__, 2 ) . '/includes/' . $clase . '.php';
			}
			$GLOBALS['__gw_meta']    = array();
			$GLOBALS['__gw_options'] = array();
		}

		public function test_con_el_aviso_activo_y_correo_se_promete(): void {
			$GLOBALS['__gw_options']['convoca_gateway_settings'] = array( 'email_confirmation' => '1' );
			update_post_meta( 601, '_convoca_payer_email', 'paga@example.test' );
			$this->assertTrue( \Convoca\Gateway\Email_Notifications::will_send_confirmation( 601 ) );
		}

		public function test_con_el_aviso_apagado_y_sin_recibo_no_se_promete(): void {
			update_post_meta( 602, '_convoca_payer_email', 'paga@example.test' );
			update_post_meta( 602, '_convoca_origin', 'link_payment' );
			$this->assertFalse( \Convoca\Gateway\Email_Notifications::will_send_confirmation( 602 ) );
		}

		public function test_un_donativo_forzado_si_se_promete(): void {
			update_post_meta( 603, '_convoca_payer_email', 'dona@example.test' );
			update_post_meta( 603, '_convoca_receipt_always', '1' );
			$this->assertTrue( \Convoca\Gateway\Email_Notifications::will_send_confirmation( 603 ) );
		}

		public function test_sin_correo_no_se_promete(): void {
			$GLOBALS['__gw_options']['convoca_gateway_settings'] = array( 'email_confirmation' => '1' );
			$this->assertFalse( \Convoca\Gateway\Email_Notifications::will_send_confirmation( 604 ) );
		}

		public function test_la_pagina_elige_el_texto(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Payment_Handler.php' );
			$this->assertStringContainsString( 'if ( Email_Notifications::will_send_confirmation( $pago_id ) )', $src );
			$this->assertStringContainsString( 'No se enviar&aacute; un correo autom&aacute;tico de confirmaci&oacute;n.', $src );
		}
	}
}
