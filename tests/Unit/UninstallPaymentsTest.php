<?php
/**
 * Desinstalar no borra el libro de pagos salvo petición expresa (gateway#29).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class UninstallPaymentsTest extends TestCase {

		private function ejecutar_uninstall( array $opciones ): void {
			$GLOBALS['__gw_options'] = $opciones;
			$GLOBALS['__gw_hijos']   = array( (object) array( 'ID' => 77, 'post_type' => 'pago' ) );
			$GLOBALS['__gw_deleted'] = array();
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'convoca-gateway/convoca-gateway.php' );
			}
			include dirname( __DIR__, 2 ) . '/uninstall.php';
		}

		/** @runInSeparateProcess */
		public function test_por_defecto_conserva_los_pagos(): void {
			$this->ejecutar_uninstall( array() );
			$this->assertSame( array(), $GLOBALS['__gw_deleted'], 'Sin petición expresa no se borra ningún pago' );
		}

		/** @runInSeparateProcess */
		public function test_la_opcion_expresa_borra_los_pagos(): void {
			$this->ejecutar_uninstall( array( 'convoca_gateway_uninstall_delete_payments' => 1 ) );
			$this->assertSame( array( array( 'id' => 77, 'force' => true ) ), $GLOBALS['__gw_deleted'] );
		}

		public function test_el_aviso_enumera_que_se_conserva(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/convoca-gateway.php' );
			$this->assertStringContainsString( 'los pagos y recibos se conservan', $src );
			$this->assertStringContainsString( 'CONVOCA_GATEWAY_DELETE_PAYMENTS_ON_UNINSTALL', $src );
		}
	}
}
