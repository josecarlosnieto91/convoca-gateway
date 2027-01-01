<?php
/**
 * La previsualización de correos sustituye las variables y la ayuda las enumera todas (#118).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Settings;
use Convoca\Gateway\Email_Notifications;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Admin_Settings.php';

final class CorreosPreviewTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_caps']    = array( 'manage_options' => true );
		$GLOBALS['__gw_sections'] = array();
		$GLOBALS['__gw_fields']   = array();
		$_GET                     = array();
		$_POST                    = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_options'], $GLOBALS['__gw_caps'], $GLOBALS['__gw_sections'], $GLOBALS['__gw_fields'] );
		$_GET  = array();
		$_POST = array();
	}

	public function test_los_ejemplos_cubren_todas_las_variables_del_motor(): void {
		$muestras = Admin_Settings::preview_samples();
		$texto    = implode( "\n", Email_Notifications::default_templates() );
		preg_match_all( '/\{[a-z_]+\}/', $texto, $m );
		$usadas = array_unique( $m[0] );

		$this->assertNotEmpty( $usadas );
		foreach ( $usadas as $variable ) {
			$this->assertArrayHasKey( $variable, $muestras, 'falta ejemplo para ' . $variable );
			$this->assertNotSame( '', (string) $muestras[ $variable ] );
		}

		foreach ( array( '{importe}', '{metodo}', '{fecha}', '{producto}', '{enlace_inscripcion}', '{enlace_pago}', '{motivo}', '{recibo_url}' ) as $v ) {
			$this->assertArrayHasKey( $v, $muestras, 'todas las variables que sustituye el motor tienen ejemplo' );
		}
	}

	public function test_la_ayuda_de_las_plantillas_enumera_todas_las_variables(): void {
		( new Admin_Settings() )->register_settings();

		$seccion = $GLOBALS['__gw_sections']['conv-gateway-settings-emails']['convoca_gateway_email_templates'] ?? null;
		$this->assertNotNull( $seccion, 'la sección de plantillas está registrada' );

		ob_start();
		call_user_func( $seccion['callback'] );
		$ayuda = (string) ob_get_clean();

		foreach ( array( '{importe}', '{metodo}', '{fecha}', '{producto}', '{enlace_inscripcion}', '{enlace_pago}', '{motivo}', '{recibo_url}' ) as $v ) {
			$this->assertStringContainsString( $v, $ayuda, 'la ayuda omite ' . $v );
		}
	}

	public function test_la_previsualizacion_sustituye_los_marcadores(): void {
		$html = Admin_Settings::preview_email_html(
			'Confirmación de pago: {producto}',
			'<p>Tu pago de {importe} para {producto} ({metodo}) el {fecha}.</p><p><a href="{recibo_url}">{recibo_url}</a></p><p><a href="{enlace_pago}">{enlace_pago}</a></p><p>Motivo: {motivo}</p><p>{enlace_inscripcion}</p>'
		);

		$this->assertStringContainsString( 'Taller de prueba', $html );
		$this->assertStringContainsString( '12,50 €', $html );
		foreach ( array( '{producto}', '{importe}', '{metodo}', '{fecha}', '{recibo_url}', '{enlace_pago}', '{motivo}', '{enlace_inscripcion}' ) as $marcador ) {
			$this->assertStringNotContainsString( $marcador, $html, 'no queda ' . $marcador . ' sin sustituir' );
		}
	}

	public function test_la_previsualizacion_se_pinta_como_documento_html_con_estilos(): void {
		$html = Admin_Settings::preview_email_html( 'Asunto', '<p>Hola</p>' );

		$this->assertStringContainsString( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( '<html', $html );
		$this->assertStringContainsString( '<style', $html, 'con la hoja de estilos del correo' );
		$this->assertStringContainsString( 'Hola', $html );
	}

	public function test_la_pantalla_de_correos_llama_al_servidor_para_previsualizar(): void {
		$_GET['tab'] = 'emails';

		ob_start();
		( new Admin_Settings() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'js-conv-gateway-preview-email', $html );
		$this->assertStringContainsString( 'convoca_gateway_preview_email', $html, 'pide la previsualización al servidor' );
		$this->assertStringContainsString( "fdPreview.append('nonce'", $html, 'con su nonce' );
	}
}
