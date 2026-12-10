<?php
/**
 * El diagnóstico no da por bueno un FUC que no puede cobrar (gateway#93).
 *
 * En modo prueba, Redsys solo atiende a los comercios habilitados en el sandbox: con un FUC de
 * producción devuelve «Pantalla de excepción» (importe 0,00, comercio vacío). El diagnóstico decía
 * «válido» mirando solo los 9 dígitos.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Diagnostic;
use PHPUnit\Framework\TestCase;

/**
 * FUC en modo prueba.
 */
final class DiagnosticoFucPruebasTest extends TestCase {

	/**
	 * Configura los ajustes del gateway.
	 *
	 * @param array $ajustes Ajustes.
	 * @return void
	 */
	private function ajustes( array $ajustes ): void {
		$GLOBALS['__gw_options']['convoca_gateway_settings'] = $ajustes;
	}

	/**
	 * Un FUC de producción en modo prueba: advertencia, no «válido».
	 */
	public function test_fuc_de_produccion_en_modo_prueba_avisa(): void {
		$this->ajustes(
			array(
				'environment'   => 'test',
				'merchant_code' => '161197496',
				'terminal'      => '100',
				'secret_key'    => 'clave-en-claro-de-prueba',
			)
		);

		$r = Diagnostic::check_merchant_code();

		$this->assertSame( Diagnostic::SEVERITY_WARNING, $r['severity'], 'no puede decir que es válido' );
		$this->assertStringContainsString( 'no es el comercio de pruebas', (string) $r['message'] );
		$this->assertStringContainsString( '999008881', (string) ( $r['fix'] ?? '' ), 'señala el comercio público' );
	}

	/**
	 * El comercio público con su clave: configuración de pruebas completa.
	 */
	public function test_comercio_publico_con_su_clave_es_ok(): void {
		$this->ajustes(
			array(
				'environment'   => 'test',
				'merchant_code' => '999008881',
				'terminal'      => '1',
				'secret_key'    => 'clave-en-claro-de-prueba',
			)
		);
		$this->ajustes(
			array(
				'environment'   => 'test',
				'merchant_code' => '999008881',
				'terminal'      => '1',
				'secret_key'    => 'sq7HjrUOBfKmC576ILgskD5srU870gJ7',
			)
		);

		$r = Diagnostic::check_merchant_code();

		$this->assertSame( Diagnostic::SEVERITY_OK, $r['severity'], 'comercio y clave de pruebas: configuración completa' );
		$this->assertStringContainsString( 'configuración de pruebas completa', (string) $r['message'] );
	}

	/**
	 * Un FUC de producción en Producción sigue siendo válido.
	 */
	public function test_fuc_de_produccion_en_produccion_es_ok(): void {
		$this->ajustes(
			array(
				'environment'   => 'production',
				'merchant_code' => '161197496',
				'terminal'      => '100',
				'secret_key'    => 'clave-en-claro-de-prueba',
			)
		);

		$r = Diagnostic::check_merchant_code();

		$this->assertSame( Diagnostic::SEVERITY_OK, $r['severity'] );
	}

	/**
	 * El comercio de pruebas en Producción también avisa.
	 */
	public function test_comercio_de_pruebas_en_produccion_avisa(): void {
		$this->ajustes(
			array(
				'environment'   => 'production',
				'merchant_code' => '999008881',
				'terminal'      => '1',
				'secret_key'    => 'clave-en-claro-de-prueba',
			)
		);

		$r = Diagnostic::check_merchant_code();

		$this->assertSame( Diagnostic::SEVERITY_WARNING, $r['severity'] );
		$this->assertStringContainsString( 'comercio público de pruebas', (string) $r['message'] );
	}
}
