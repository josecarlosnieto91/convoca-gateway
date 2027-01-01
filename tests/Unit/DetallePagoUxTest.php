<?php
/**
 * La ficha de un pago tiene título de documento y distingue una plantilla de enlace (#116).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Core\Logger;
use Convoca\Gateway\Admin_Payments;
use PHPUnit\Framework\TestCase;

final class DetallePagoUxTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_caps']    = array( 'convoca_view_payments' => true, 'manage_options' => true );
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_actions'] = array();
		$GLOBALS['__gw_filtros'] = array();
		$GLOBALS['__gw_hooks']   = array();
		$GLOBALS['__gw_die_title'] = '';
		$GLOBALS['__gw_die_args']  = array();
		Logger::$escritos         = array();
		Logger::$logs             = array();
		$_GET                     = array();
		$_POST                    = array();
		$_REQUEST                 = array();
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['__gw_meta'],
			$GLOBALS['__gw_posts'],
			$GLOBALS['__gw_caps'],
			$GLOBALS['__gw_options'],
			$GLOBALS['__gw_actions'],
			$GLOBALS['__gw_filtros'],
			$GLOBALS['__gw_hooks'],
			$GLOBALS['__gw_die_title'],
			$GLOBALS['__gw_die_args']
		);
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	private function pago( int $id, array $meta ): void {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';
		foreach ( $meta as $k => $v ) {
			$GLOBALS['__gw_meta'][ $id ][ '_convoca_' . $k ] = $v;
		}
	}

	private function ficha( int $id ): string {
		$_GET = array(
			'page' => 'conv-gateway-payments-detail',
			'id'   => $id,
		);

		ob_start();
		( new Admin_Payments() )->render_detail();

		return (string) ob_get_clean();
	}

	public function test_el_titulo_del_documento_se_engancha_antes_de_pintar(): void {
		$this->pago(
			40,
			array(
				'order_id'     => 'CV-260922-0060',
				'status'       => 'paid',
				'amount_cents' => 2500,
				'method'       => 'tarjeta',
				'origin'       => 'enroll',
				'origin_id'    => 7,
			)
		);
		$_GET = array(
			'page' => 'conv-gateway-payments-detail',
			'id'   => 40,
		);

		$pagos = new Admin_Payments();

		// El título se prepara en admin_init (antes de wp-admin/admin-header.php): si se engancha
		// dentro de render_detail(), WordPress ya ha impreso `<title>` (#116).
		$enganches = array_filter(
			$GLOBALS['__gw_hooks'],
			static fn( $h ) => 'admin_init' === $h[0] && is_array( $h[1] ) && 'preparar_detalle' === $h[1][1]
		);
		$this->assertNotEmpty( $enganches, 'el detalle se prepara en admin_init' );
		$this->assertFalse( has_filter( 'admin_title' ), 'el constructor solo engancha el hook, no el filtro todavía' );

		$pagos->preparar_detalle();

		$this->assertTrue( has_filter( 'admin_title' ), 'el filtro ya está enganchado antes de pintar la ficha' );
		$titulo = apply_filters( 'admin_title', ' ‹ Convoca Dev — WordPress', '' );

		$this->assertStringContainsString( 'Pago CV-260922-0060', $titulo, 'la pestaña del navegador nombra el pago' );
		$this->assertStringContainsString( 'Entidad de prueba', $titulo, 'y conserva el nombre del sitio' );

		ob_start();
		$pagos->render_detail();
		ob_get_clean();
	}

	public function test_el_404_tiene_titulo_propio_y_estado_404_antes_de_pintar(): void {
		$_GET = array(
			'page' => 'conv-gateway-payments-detail',
			'id'   => 0,
		);

		try {
			( new Admin_Payments() )->preparar_detalle();
			$this->fail( 'sin pago tiene que morir con wp_die antes de la cabecera' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Pago no encontrado', $e->getMessage() );
		}

		$this->assertSame( 'Pago no encontrado', $GLOBALS['__gw_die_title'], 'la pestaña del 404 también se titula' );
		$this->assertSame( 404, $GLOBALS['__gw_die_args']['response'] ?? null, 'el 404 sale con estado 404 real' );
	}

	public function test_un_cpt_que_no_es_pago_tambien_da_404_antes_de_pintar(): void {
		$GLOBALS['__gw_posts'][30] = 'page';
		$_GET                       = array(
			'page' => 'conv-gateway-payments-detail',
			'id'   => 30,
		);

		try {
			( new Admin_Payments() )->preparar_detalle();
			$this->fail( 'una página no es un pago' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Pago no encontrado', $e->getMessage() );
		}

		$this->assertSame( 404, $GLOBALS['__gw_die_args']['response'] ?? null );
	}

	public function test_la_plantilla_de_enlace_se_distingue_y_no_ofrece_acciones_de_cobro(): void {
		$this->pago(
			50,
			array(
				'order_id'      => 'CV-LINK-50',
				'status'        => 'pending',
				'amount_cents'  => 1500,
				'method'        => 'any',
				'origin'        => 'link_payment',
				'origin_id'     => 0,
				'link_key'      => 'tok-50',
				'product_desc'  => 'Cuota socio',
			)
		);

		$html = $this->ficha( 50 );

		$this->assertStringContainsString( 'Enlace #CV-LINK-50', $html, 'es un enlace, no un pago' );
		$this->assertStringContainsString( 'Editar enlace', $html );
		$this->assertStringContainsString( 'page=conv-gateway-links&action=edit&id=50', $html );
		$this->assertStringContainsString( 'convoca_gateway_pago=50', $html, 'con su URL para copiar' );
		$this->assertStringContainsString( 'tok-50', $html );

		$this->assertStringNotContainsString( 'Confirmar Pago Manual', $html, 'una plantilla no se cobra a mano' );
		$this->assertStringNotContainsString( 'Este pago es una donación', $html );
		$this->assertStringNotContainsString( 'Reenviar email de confirmación', $html );
	}

	public function test_metodo_y_origen_legibles_sin_slug_ni_id_cero(): void {
		$this->pago(
			51,
			array(
				'order_id'     => 'CV-LINK-51',
				'status'       => 'pending',
				'amount_cents' => 1500,
				'method'       => 'any',
				'origin'       => 'link_payment',
				'origin_id'    => 0,
			)
		);

		$html = $this->ficha( 51 );

		$this->assertStringContainsString( 'Cualquiera', $html, 'el método sale con su etiqueta' );
		$this->assertStringNotContainsString( '>Any<', $html );
		$this->assertStringContainsString( 'Enlace de pago', $html );
		$this->assertStringNotContainsString( 'link_payment', $html );
		$this->assertStringNotContainsString( '(#0)', $html, 'un origen sin id no pinta un cero' );
	}

	public function test_las_etiquetas_de_la_ficha_son_las_del_listado(): void {
		$this->pago(
			52,
			array(
				'order_id'     => 'PED-52',
				'status'       => 'paid',
				'amount_cents' => 1000,
				'method'       => 'tarjeta',
				'origin'       => 'enroll',
				'origin_id'    => 9,
				'product_desc' => 'Taller',
			)
		);

		$html = $this->ficha( 52 );

		$this->assertStringContainsString( '<th>Pedido</th>', $html );
		$this->assertStringContainsString( '<th>Concepto</th>', $html );
		$this->assertStringNotContainsString( 'ID Pedido', $html );
		$this->assertStringNotContainsString( 'Descripción producto', $html );
	}
}
