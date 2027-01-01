<?php
/**
 * Nombre accesible en cada campo del panel del gateway (#108).
 *
 * Axe los marcaba críticos en Ajustes (14 campos + 5 selects), Correos (4), Editar enlace (1),
 * el listado de pagos (casillas + 3 selects) y el de enlaces (casillas): el texto de la fila está
 * en el `<th>` del `form-table`, que no asocia con el control.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Links;
use Convoca\Gateway\Admin_Payments;
use Convoca\Gateway\Admin_Settings;
use PHPUnit\Framework\TestCase;

final class AccesibilidadCamposAdminTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']      = array();
		$GLOBALS['__gw_posts']     = array();
		$GLOBALS['__gw_caps']      = array( 'convoca_view_payments' => true, 'manage_options' => true );
		$GLOBALS['__gw_options']   = array();
		$GLOBALS['__gw_hooks']     = array();
		$GLOBALS['__gw_menus']     = array();
		$GLOBALS['__gw_submenus']  = array();
		$GLOBALS['__gw_actions']   = array();
		$GLOBALS['__gw_busquedas'] = array();
		$GLOBALS['__gw_paginacion'] = array();
		$GLOBALS['__gw_settings_errors'] = array();
		$_GET = array();
		if ( ! defined( 'CONVOCA_IMAGES_URL' ) ) {
			define( 'CONVOCA_IMAGES_URL', 'https://example.test/plugin-core/images/' );
		}
	}

	protected function tearDown(): void {
		$_GET = array();
	}

	/**
	 * Ejecuta un método privado de Admin_Settings capturando su salida.
	 */
	private function campo( string $key, array $field ): string {
		$metodo = new \ReflectionMethod( Admin_Settings::class, 'render_form_field' );

		ob_start();
		$metodo->invoke( new Admin_Settings(), $key, $field );
		return (string) ob_get_clean();
	}

	public function test_los_campos_de_texto_llevan_id_y_nombre_accesible(): void {
		$html = $this->campo( 'merchant_code', array( 'label' => 'Código de comercio (FUC)', 'type' => 'text' ) );

		$this->assertStringContainsString( 'id="convoca_gateway_merchant_code"', $html );
		$this->assertStringContainsString( 'aria-label="Código de comercio (FUC)"', $html );
	}

	public function test_los_selects_y_las_areas_de_texto_tambien(): void {
		$select = $this->campo( 'default_method', array( 'label' => 'Método por defecto', 'type' => 'select', 'options' => array( 'any' => 'Cualquiera' ) ) );
		$this->assertStringContainsString( 'aria-label="Método por defecto"', $select );
		$this->assertStringContainsString( 'id="convoca_gateway_default_method"', $select );

		$area = $this->campo( 'email_success_body', array( 'label' => 'Cuerpo (Éxito)', 'type' => 'textarea' ) );
		$this->assertStringContainsString( 'aria-label="Cuerpo (Éxito)"', $area );
		$this->assertStringContainsString( 'id="convoca_gateway_email_success_body"', $area );

		$check = $this->campo( 'email_confirmation', array( 'label' => 'Habilitar confirmación de pago', 'type' => 'checkbox' ) );
		$this->assertStringContainsString( 'aria-label="Habilitar confirmación de pago"', $check );
	}

	public function test_los_desplegables_de_pagina_tienen_etiqueta_asociada(): void {
		$metodo = new \ReflectionMethod( Admin_Settings::class, 'render_page_dropdown' );

		ob_start();
		$metodo->invoke( new Admin_Settings(), 'payment_page_id', 'Página de pago ([convoca_pago])' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<label class="screen-reader-text" for="convoca_gateway_payment_page_id">', $html );
		$this->assertStringContainsString( 'id="convoca_gateway_payment_page_id"', $html );
	}

	public function test_las_casillas_de_los_listados_nombran_su_fila(): void {
		$GLOBALS['__gw_meta'][501] = array( '_convoca_order_id' => 'CV-260922-0060' );

		$pagos = ( new Admin_Payments() )->column_cb( (object) array( 'ID' => 501 ) );
		$this->assertStringContainsString( 'aria-label="Seleccionar pago CV-260922-0060"', $pagos );

		$enlaces = ( new Admin_Links() )->column_cb( (object) array( 'ID' => 501 ) );
		$this->assertStringContainsString( 'aria-label="Seleccionar enlace CV-260922-0060"', $enlaces );
	}

	public function test_los_selects_de_filtro_tienen_nombre_accesible(): void {
		$metodo = new \ReflectionMethod( Admin_Payments::class, 'extra_tablenav' );

		ob_start();
		$metodo->invoke( new Admin_Payments(), 'top' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="status_filter" aria-label="Estado"', $html );
		$this->assertStringContainsString( 'name="method_filter" aria-label="Método"', $html );
		$this->assertStringContainsString( 'name="origin_filter" aria-label="Origen"', $html );
	}

	public function test_el_campo_enlace_de_la_edicion_tiene_etiqueta(): void {
		$GLOBALS['__gw_posts'] = array( 7 => 'pago' );
		$GLOBALS['__gw_meta'][7] = array(
			'_convoca_order_id'   => 'LINK-007',
			'_convoca_link_key'   => 'clave-007',
			'_convoca_expires_at' => time() + 86400,
			'_convoca_concepto'   => 'Donativo',
		);

		ob_start();
		( new Admin_Links() )->render_edit( 7 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<label class="screen-reader-text" for="convoca_enlace_url">', $html );
		$this->assertStringContainsString( 'id="convoca_enlace_url"', $html );
	}
}
