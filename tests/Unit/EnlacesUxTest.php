<?php
/**
 * El listado y la edición de enlaces hablan un solo idioma y no mezclan estado con contador (#115).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Links;
use Convoca\Gateway\Admin_Record_Actions;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Admin_Links.php';

final class EnlacesUxTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_caps']    = array( 'convoca_view_payments' => true, 'manage_options' => true, 'convoca_manage_payments' => true );
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_posts']   = array();
		$_GET                    = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_meta'], $GLOBALS['__gw_caps'], $GLOBALS['__gw_options'], $GLOBALS['__gw_posts'] );
		$_GET = array();
	}

	private function enlace( int $id, array $meta ): \WP_Post {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';
		foreach ( $meta as $clave => $valor ) {
			$GLOBALS['__gw_meta'][ $id ][ '_convoca_' . $clave ] = $valor;
		}
		$post            = new \WP_Post( $id );
		$post->post_type = 'pago';

		return $post;
	}

	public function test_el_estado_vacio_explica_para_que_sirve_y_ofrece_crear_uno(): void {
		ob_start();
		( new Admin_Links() )->no_items();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'plantilla', $html, 'explica qué es un enlace de pago' );
		$this->assertStringContainsString( 'Crear enlace de pago', $html, 'con un botón dentro del área vacía' );
		$this->assertStringContainsString( 'page=conv-gateway-generador', $html );
	}

	public function test_la_fecha_de_generacion_se_lee_igual_que_la_caducidad(): void {
		$futuro = time() + 86400;
		$html   = ( new Admin_Links() )->column_created( $this->enlace( 10, array( 'created_at' => '2026-10-01 09:30:00' ) ) );
		$caduca = ( new Admin_Links() )->column_expires( $this->enlace( 11, array( 'expires_at' => $futuro ) ) );

		$this->assertStringContainsString( '01/10/2026 09:30', $html );
		$this->assertStringNotContainsString( '2026-10-01', $html, 'la tabla no mezcla ISO con dd/mm/aaaa' );
		$this->assertStringContainsString( wp_date( 'd/m/Y H:i', $futuro ), $caduca );
	}

	public function test_la_columna_estado_no_mezcla_contador_y_hay_columna_de_cobros(): void {
		$columnas = ( new Admin_Links() )->get_columns();

		$this->assertSame( 'Estado', $columnas['active'] );
		$this->assertArrayHasKey( 'cobros', $columnas, 'el contador de cobros tiene su propia columna' );
		$this->assertSame( 'Cobros', $columnas['cobros'] );

		$GLOBALS['__gw_hijos'] = array( new \WP_Post( 61 ), new \WP_Post( 62 ) );
		$item                  = $this->enlace( 12, array( 'expires_at' => time() + 86400 ) );

		$estado = ( new Admin_Links() )->column_active( $item );
		$cobros = ( new Admin_Links() )->column_cobros( $item );

		$this->assertStringContainsString( 'Activo', $estado );
		$this->assertStringNotContainsString( 'cobro', $estado, 'el estado es estado, no un contador' );
		$this->assertStringContainsString( '2 cobros', $cobros );
	}

	public function test_el_aviso_de_borrado_dice_cobros(): void {
		$GLOBALS['__gw_meta'][90] = array(
			'_convoca_order_id'   => 'LINK-090',
			'_convoca_product_desc' => 'Taller',
			'_convoca_amount_cents' => 1000,
		);
		$GLOBALS['__gw_posts'][90] = 'pago';
		$GLOBALS['__gw_hijos']     = array( 101, 102 );

		ob_start();
		Admin_Record_Actions::render_confirm( 'enlace', array( 90 ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'cobros', $html );
		$this->assertStringNotContainsString( 'aportaciones', $html, 'son cobros, no aportaciones' );
	}

	public function test_el_nombre_del_campo_email_es_el_mismo_en_listado_y_edicion(): void {
		$columnas = ( new Admin_Links() )->get_columns();
		$this->assertSame( 'Email del destinatario', $columnas['email'] );

		$GLOBALS['__gw_meta'][30] = array(
			'_convoca_order_id'         => 'PED-030',
			'_convoca_link_key'         => 'abc',
			'_convoca_product_desc'     => 'Cuota',
			'_convoca_amount_cents'     => 1250,
			'_convoca_method'           => 'any',
			'_convoca_recipient_email'  => 'socia@example.com',
			'_convoca_created_at'       => '2026-10-01 09:30:00',
			'_convoca_expires_at'       => 0,
			'_convoca_open_amount'      => '',
		);
		$GLOBALS['__gw_posts'][30] = 'pago';

		ob_start();
		( new Admin_Links() )->render_edit( 30 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Email del destinatario', $html );
		$this->assertStringNotContainsString( 'Email de notificación', $html );
		$this->assertStringContainsString( 'type="number"', $html, 'el importe se escribe igual que en el generador' );
		$this->assertStringContainsString( 'value="12.50"', $html, 'con punto decimal y dos cifras' );
		$this->assertStringNotContainsString( 'value="12,50"', $html );
		$this->assertStringContainsString( '01/10/2026 09:30', $html, 'la fecha del pedido se lee como en el listado' );
		$this->assertStringNotContainsString( '2026-10-01 09:30:00', $html );
	}

	public function test_el_generador_usa_la_misma_etiqueta_de_metodo_que_la_edicion(): void {
		require_once dirname( __DIR__, 2 ) . '/admin/class-admin-generador.php';
		$GLOBALS['__gw_options'] = array( 'convoca_gateway_settings' => array() );
		$_POST                   = array();

		ob_start();
		( new \Convoca\Gateway\Admin_Generador() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Cualquier método (lo elige quien paga)', $html );
		$this->assertStringNotContainsString( 'Cualquiera (usuario elige)', $html );
	}
}
