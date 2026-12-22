<?php
/**
 * El plugin arranca sin `vendor/` gracias al autoloader de reserva (H-085).
 *
 * El ZIP no lleva `vendor/` cuando se construye con `.distignore`: si las clases de
 * includes/ y admin/ solo se cargan por Composer, activar el plugin sin vendor mata el
 * sitio en `plugins_loaded` (y al incluir el fichero principal para la fachada de cobros).
 *
 * Se prueba en un proceso aparte, con una copia del fichero principal en un directorio
 * sin vendor/, para reproducir exactamente el paquete.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class AutoloadReservaTest extends TestCase {

	private string $tmp = '';

	protected function setUp(): void {
		parent::setUp();
		$this->tmp = sys_get_temp_dir() . '/convoca-gateway-sin-vendor-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp, 0777, true );
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp && is_dir( $this->tmp ) ) {
			foreach ( (array) scandir( $this->tmp ) as $entrada ) {
				if ( '.' === $entrada || '..' === $entrada ) {
					continue;
				}
				$ruta = $this->tmp . '/' . $entrada;
				if ( is_link( $ruta ) || is_file( $ruta ) ) {
					unlink( $ruta );
				}
			}
			rmdir( $this->tmp );
		}

		parent::tearDown();
	}

	/**
	 * Arranca el fichero principal en un WordPress mínimo sin vendor/.
	 */
	public function test_el_plugin_carga_sus_clases_sin_vendor(): void {
		$repo = dirname( __DIR__, 2 );

		copy( $repo . '/convoca-gateway.php', $this->tmp . '/convoca-gateway.php' );
		symlink( $repo . '/includes', $this->tmp . '/includes' );
		symlink( $repo . '/admin', $this->tmp . '/admin' );

		$boot = "<?php\n"
			. "define( 'ABSPATH', " . var_export( $repo . '/', true ) . " );\n"
			. "define( 'WP_DEBUG', true );\n"
			. 'require ' . var_export( $repo . '/tests/stubs.php', true ) . ";\n"
			. 'require ' . var_export( $repo . '/tests/StubLogger.php', true ) . ";\n"
			. 'require ' . var_export( $repo . '/tests/StubMailer.php', true ) . ";\n"
			. 'require ' . var_export( $repo . '/tests/StubCoreUtils.php', true ) . ";\n"
			. 'require ' . var_export( $repo . '/tests/StubLicenseManager.php', true ) . ";\n"
			. "if ( ! class_exists( 'Convoca\\\\Core\\\\License_Manager' ) ) {\n"
			. "    class_alias( 'Convoca\\\\Gateway\\\\Tests\\\\License_Manager_Doble', 'Convoca\\\\Core\\\\License_Manager' );\n"
			. "}\n"
			. 'require ' . var_export( $repo . '/tests/StubAndamiajeAdmin.php', true ) . ";\n"
			. 'require ' . var_export( $this->tmp . '/convoca-gateway.php', true ) . ";\n"
			. "echo class_exists( 'Convoca\\\\Gateway\\\\CPT_Pago' ) ? \"OK_CPT\\n\" : \"NO_CPT\\n\";\n"
			. "echo class_exists( 'Convoca\\\\Gateway\\\\Payment_Handler' ) ? \"OK_HANDLER\\n\" : \"NO_HANDLER\\n\";\n"
			. "echo class_exists( 'Convoca\\\\Gateway\\\\Admin_Generador' ) ? \"OK_ADMIN\\n\" : \"NO_ADMIN\\n\";\n";

		$boot_file = $this->tmp . '/boot.php';
		file_put_contents( $boot_file, $boot );

		$proc = proc_open(
			array( PHP_BINARY, $boot_file ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$tuberias
		);

		$this->assertIsResource( $proc, 'No se ha podido lanzar el proceso de prueba.' );

		$salida = (string) stream_get_contents( $tuberias[1] ) . (string) stream_get_contents( $tuberias[2] );
		fclose( $tuberias[1] );
		fclose( $tuberias[2] );
		$codigo = proc_close( $proc );

		$this->assertSame( 0, $codigo, 'El plugin no puede morir al cargar sin vendor/.' . "\n" . $salida );
		$this->assertStringContainsString( 'OK_CPT', $salida );
		$this->assertStringContainsString( 'OK_HANDLER', $salida );
		$this->assertStringContainsString( 'OK_ADMIN', $salida );
		$this->assertStringNotContainsString( 'Fatal error', $salida );
	}
}
