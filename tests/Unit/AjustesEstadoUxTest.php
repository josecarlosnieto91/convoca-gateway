<?php
/**
 * La pestaña de Estado y la cabecera de Ajustes, sin saltos de encabezado ni ruido interno (#117).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Settings;
use Convoca\Gateway\Diagnostic;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Admin_Settings.php';

final class AjustesEstadoUxTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_options']      = array();
		$GLOBALS['__gw_caps']         = array( 'manage_options' => true );
		$GLOBALS['__gw_sections']     = array();
		$GLOBALS['__gw_fields']       = array();
		$GLOBALS['__gw_settings_errors'] = array();
		$_GET                         = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_options'], $GLOBALS['__gw_caps'], $GLOBALS['__gw_sections'], $GLOBALS['__gw_fields'], $GLOBALS['__gw_settings_errors'] );
		$_GET = array();
	}

	private function pagina( string $tab ): string {
		$_GET = array( 'tab' => $tab );

		ob_start();
		( new Admin_Settings() )->render_page();

		return (string) ob_get_clean();
	}

	public function test_el_resumen_del_estado_es_h2(): void {
		$metodo = new \ReflectionMethod( Admin_Settings::class, 'render_status_tab' );

		ob_start();
		$metodo->invoke( new Admin_Settings() );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h2>Estado:', $html );
		$this->assertStringNotContainsString( '<h3>Estado:', $html, 'un h3 colgando del h1 es un salto' );
	}

	public function test_la_ayuda_del_fuc_no_cita_numeros_de_issue(): void {
		( new Admin_Settings() )->register_settings();

		ob_start();
		call_user_func( $GLOBALS['__gw_fields']['convoca_gateway_merchant_code']['callback'] );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Pantalla de excepción', $html );
		$this->assertStringNotContainsString( 'gateway#', $html );
	}

	public function test_la_seccion_vacia_de_pagos_recurrentes_no_se_registra(): void {
		( new Admin_Settings() )->register_settings();

		foreach ( (array) $GLOBALS['__gw_sections'] as $secciones ) {
			$this->assertArrayNotHasKey( 'convoca_gateway_recurring', (array) $secciones, 'un h2 de PRO sin ningún ajuste debajo estorba' );
		}
	}

	public function test_la_cabecera_no_pinta_el_logo_de_biodevas(): void {
		$html = $this->pagina( 'general' );

		$this->assertStringNotContainsString( 'logo.png', $html );
		$this->assertStringContainsString( 'Pasarela de pago', $html, 'el encabezado sigue nombrando la pantalla' );
	}

	public function test_las_pestanas_marcan_la_activa(): void {
		$html = $this->pagina( 'emails' );

		$this->assertMatchesRegularExpression( '/<nav class="nav-tab-wrapper"[^>]*aria-label="[^"]+"/', $html );
		$this->assertMatchesRegularExpression( '/href="\?page=conv-gateway-settings&tab=emails"[^>]*aria-current="page"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/href="\?page=conv-gateway-settings&tab=general"[^>]*aria-current/', $html );
	}

	public function test_el_aviso_del_fuc_no_imprime_la_clave_publica_de_pruebas(): void {
		$GLOBALS['__gw_options']['convoca_gateway_settings'] = array(
			'environment'   => 'test',
			'merchant_code' => '999008881',
			'terminal'      => '1',
			'secret_key'    => 'clave-de-produccion-larga-1234',
		);

		$r = Diagnostic::check_merchant_code();

		$this->assertStringNotContainsString( 'sq7HjrUOBfKmC576ILgskD5srU870gJ7', (string) ( $r['fix'] ?? '' ), 'el aviso no escupe la clave pública' );
		$this->assertStringNotContainsString( 'sq7HjrUOBfKmC576ILgskD5srU870gJ7', (string) ( $r['message'] ?? '' ) );
	}
}
