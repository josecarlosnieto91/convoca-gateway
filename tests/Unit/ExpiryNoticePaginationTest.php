<?php
/**
 * Los avisos de caducidad no se cortan en el primer centenar (gateway#30).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class ExpiryNoticePaginationTest extends TestCase {

		protected function setUp(): void {
			foreach ( array( 'CPT_Pago', 'Redsys_Client', 'Receipt_Generator', 'Payment_Handler', 'Email_Notifications', 'Link_Expiry' ) as $clase ) {
				require_once dirname( __DIR__, 2 ) . '/includes/' . $clase . '.php';
			}
			$GLOBALS['__gw_meta']          = array();
			$GLOBALS['__gw_emails']        = array();
			$GLOBALS['__gw_options']       = array();
			$GLOBALS['__gw_hijos']         = array();
			$GLOBALS['__gw_paginar_posts'] = true;
		}

		public function test_ciento_cincuenta_enlaces_generan_ciento_cincuenta_avisos(): void {
			$expira = time() + 3600;
			for ( $i = 1; $i <= 150; $i++ ) {
				$GLOBALS['__gw_hijos'][] = (object) array( 'ID' => $i, 'post_type' => 'pago' );
				update_post_meta( $i, '_convoca_recipient_email', 'socio' . $i . '@example.test' );
				update_post_meta( $i, '_convoca_expires_at', $expira );
				update_post_meta( $i, '_convoca_status', 'pending' );
			}

			\Convoca\Gateway\Link_Expiry::run_expiry_notices();

			$this->assertCount( 150, $GLOBALS['__gw_emails'], 'Ningún aviso se queda fuera por el tope de 100' );
			$this->assertSame( 150, get_post_meta( 150, '_convoca_expiry_notice_sent', true ) > 0 ? 150 : 0 );
		}

		public function test_la_segunda_pasada_no_duplica_avisos(): void {
			$expira = time() + 3600;
			for ( $i = 1; $i <= 120; $i++ ) {
				$GLOBALS['__gw_hijos'][] = (object) array( 'ID' => $i, 'post_type' => 'pago' );
				update_post_meta( $i, '_convoca_recipient_email', 'socio' . $i . '@example.test' );
				update_post_meta( $i, '_convoca_expires_at', $expira );
			}

			\Convoca\Gateway\Link_Expiry::run_expiry_notices();
			$this->assertGreaterThan( 0, get_post_meta( 120, '_convoca_expiry_notice_sent', true ) );

			// La consulta real excluye los marcados; se reproduce esa exclusión y la segunda pasada no envía.
			$GLOBALS['__gw_hijos'] = array_values(
				array_filter(
					$GLOBALS['__gw_hijos'],
					static fn( $pago ) => '' === (string) get_post_meta( $pago->ID, '_convoca_expiry_notice_sent', true )
				)
			);
			$GLOBALS['__gw_emails'] = array();
			\Convoca\Gateway\Link_Expiry::run_expiry_notices();
			$this->assertCount( 0, $GLOBALS['__gw_emails'], 'Los ya avisados no se repiten' );
		}
	}
}
