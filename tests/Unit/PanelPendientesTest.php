<?php
/**
 * Panel de Control: avisos de pagos pendientes (core#150).
 *
 * Por qué existe: el panel del ecosistema admite avisos de cada módulo, y la cifra **tiene que salir
 * de la misma consulta que el listado filtrado**. Se comprueba aquí que el contador reutiliza la
 * consulta de la pantalla (incluido el filtro que separa los enlaces de pago, que no son cobros) y que
 * el aviso lleva a la pantalla ya filtrada.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests\Unit;

use Convoca\Gateway\Admin_Payments;
use PHPUnit\Framework\TestCase;

final class PanelPendientesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_caps']         = array();
		$GLOBALS['__gw_query_pages']  = null;
		\WP_Query::$ultimo            = array();
	}

	/**
	 * La consulta del listado filtra por estado y deja fuera los enlaces de pago.
	 */
	public function test_la_consulta_del_listado_filtra_por_estado_y_excluye_enlaces(): void {
		$args = Admin_Payments::consulta( array( 'status_filter' => 'pending' ) );

		$this->assertSame( 'pago', $args['post_type'] );
		$this->assertContains( 'publish', $args['post_status'] );

		$estados = array();
		foreach ( $args['meta_query'] as $clave => $clausula ) {
			if ( isset( $clausula['key'] ) && '_convoca_status' === $clausula['key'] ) {
				$estados[] = $clausula['value'];
			}
		}
		$this->assertSame( array( 'pending' ), $estados, 'filtra por pendiente' );
		$this->assertArrayHasKey( 'convoca_sin_enlaces', $args['meta_query'], 'los enlaces no son cobros' );
	}

	/**
	 * El contador usa esa consulta y no otra: si se contara por otro camino, panel y listado
	 * podrían decir números distintos.
	 */
	public function test_el_contador_usa_la_consulta_del_listado(): void {
		$this->assertSame( 0, Admin_Payments::contar_pendientes() );

		$args = \WP_Query::$ultimo;

		$this->assertSame( 'pago', $args['post_type'] );
		$this->assertSame( -1, $args['posts_per_page'], 'cuenta todas, no la página 1' );
		$this->assertSame( 'ids', $args['fields'] );
		$this->assertArrayHasKey( 'convoca_sin_enlaces', $args['meta_query'] );
	}

	/**
	 * El aviso lleva la cifra y enlaza a la pantalla con el filtro puesto.
	 */
	public function test_el_aviso_lleva_a_la_pantalla_filtrada(): void {
		$items = Admin_Payments::anunciar_pendientes( array() );

		$this->assertArrayHasKey( 'pagos_pendientes', $items );
		$this->assertSame( 0, $items['pagos_pendientes']['cuenta'] );
		$this->assertStringContainsString( 'conv-gateway-payments', $items['pagos_pendientes']['url'] );
		$this->assertStringContainsString( 'status_filter=pending', $items['pagos_pendientes']['url'] );
	}

	/**
	 * Quien no puede ver los pagos no recibe el aviso: el panel no delata cifras de una pantalla
	 * que no le abre.
	 */
	public function test_sin_permiso_no_aporta_el_aviso(): void {
		$GLOBALS['__gw_caps']['convoca_view_payments'] = false;

		$items = Admin_Payments::anunciar_pendientes( array( 'otro' => array( 'texto' => 'x', 'cuenta' => 1, 'url' => '/' ) ) );

		$this->assertArrayNotHasKey( 'pagos_pendientes', $items );
		$this->assertArrayHasKey( 'otro', $items, 'lo de los demás se respeta' );
	}
}
