<?php
/**
 * El diagnóstico honra las constantes de wp-config (H-087).
 *
 * Una instalación que define CONVOCA_GATEWAY_SECRET_KEY y CONVOCA_GATEWAY_MERCHANT_CODE
 * cobra y firma bien, pero Estado decía que faltaban la clave y el FUC porque solo miraba
 * la opción guardada en la base.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class DiagnosticoConstantesTest extends TestCase {

	/**
	 * El diagnóstico se ejecuta en un proceso aparte porque las constantes no se pueden
	 * desdefinir después y contaminarían al resto de la suite.
	 */
	public function test_el_diagnostico_ve_la_clave_y_el_fuc_de_wp_config(): void {
		$repo = dirname( __DIR__, 2 );

		$script = "<?php\n"
			. 'require ' . var_export( $repo . '/tests/bootstrap.php', true ) . ";\n"
			. "define( 'CONVOCA_GATEWAY_SECRET_KEY', 'sq7HjrUOBfKmC576ILgskD5srU870gJ7' );\n"
			. "define( 'CONVOCA_GATEWAY_MERCHANT_CODE', '999008881' );\n"
			. "\$GLOBALS['__gw_options']['convoca_gateway_settings'] = array( 'environment' => 'test', 'terminal' => '1' );\n"
			. '$ambiente = \Convoca\Gateway\Diagnostic::check_environment();' . "\n"
			. '$fuc = \Convoca\Gateway\Diagnostic::check_merchant_code();' . "\n"
			. "echo json_encode( array( 'ambiente' => \$ambiente, 'fuc' => \$fuc ) );\n";

		$archivo = tempnam( sys_get_temp_dir(), 'convoca-diag-' );
		$this->assertIsString( $archivo );
		file_put_contents( $archivo, $script );

		$proc = proc_open(
			array( PHP_BINARY, $archivo ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$tuberias
		);

		$this->assertIsResource( $proc );
		$salida = (string) stream_get_contents( $tuberias[1] ) . (string) stream_get_contents( $tuberias[2] );
		fclose( $tuberias[1] );
		fclose( $tuberias[2] );
		$codigo = proc_close( $proc );
		unlink( $archivo );

		$this->assertSame( 0, $codigo, $salida );
		$datos = json_decode( trim( $salida ), true );
		$this->assertIsArray( $datos, 'Salida inesperada del diagnóstico: ' . $salida );

		$this->assertNotSame( 'error', $datos['ambiente']['severity'], 'La clave de wp-config sí funciona: no es un error.' );
		$this->assertNotSame( 'error', $datos['fuc']['severity'], 'El FUC de wp-config sí funciona: no es un error.' );
		$this->assertStringNotContainsString( 'no configurada', (string) $datos['ambiente']['message'] );
		$this->assertStringNotContainsString( 'No configurado', (string) $datos['fuc']['message'] );
	}
}
