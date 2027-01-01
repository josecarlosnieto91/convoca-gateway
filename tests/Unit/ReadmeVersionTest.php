<?php
/**
 * El README declara la versión y el PHP reales (gateway#34).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class ReadmeVersionTest extends TestCase {

		public function test_el_readme_coincide_con_la_cabecera(): void {
			$raiz = dirname( __DIR__, 2 );
			exec( 'bash ' . escapeshellarg( $raiz . '/bin/comprobar-readme.sh' ) . ' 2>&1', $salida, $rc );
			$this->assertSame( 0, $rc, implode( "\n", $salida ) );
		}

		/**
		 * «Tested up to» dice lo mismo en la cabecera y en readme.txt (#101).
		 */
		public function test_tested_up_to_coincide_en_cabecera_y_readme(): void {
			$raiz     = dirname( __DIR__, 2 );
			$cabecera = (string) file_get_contents( $raiz . '/convoca-gateway.php' );
			$readme   = (string) file_get_contents( $raiz . '/readme.txt' );

			preg_match( '/^\s*\*\s*Tested up to:\s*(\S+)/m', $cabecera, $m1 );
			preg_match( '/^Tested up to:\s*(\S+)/m', $readme, $m2 );

			$this->assertNotEmpty( $m1[1] ?? '', 'la cabecera declara Tested up to' );
			$this->assertSame( trim( $m1[1] ), trim( $m2[1] ?? '' ), 'cabecera y readme.txt no pueden dar dos cifras' );
		}

		/**
		 * El guard del README compara también «Tested up to» (prueba en negativo sobre una copia).
		 */
		public function test_el_guard_del_readme_detecta_tested_up_to_distinto(): void {
			$raiz  = dirname( __DIR__, 2 );
			$copia = sys_get_temp_dir() . '/gw-readme-' . uniqid();
			mkdir( $copia . '/bin', 0777, true );
			copy( $raiz . '/bin/comprobar-readme.sh', $copia . '/bin/comprobar-readme.sh' );
			copy( $raiz . '/README.md', $copia . '/README.md' );
			$cabecera = (string) file_get_contents( $raiz . '/convoca-gateway.php' );
			$cabecera = (string) preg_replace( '/^(\s*\*\s*Tested up to:\s*)\S+/m', '${1}7.1.3', $cabecera );
			file_put_contents( $copia . '/convoca-gateway.php', $cabecera );
			file_put_contents(
				$copia . '/readme.txt',
				"=== Convoca Gateway ===\nTested up to: 7.2\n"
			);

			exec( 'bash ' . escapeshellarg( $copia . '/bin/comprobar-readme.sh' ) . ' 2>&1', $salida, $rc );
			exec( 'rm -rf ' . escapeshellarg( $copia ) );

			$this->assertNotSame( 0, $rc, 'el guard tiene que cazar la discrepancia' );
			$this->assertStringContainsString( 'Tested up to', implode( "\n", $salida ) );
		}
	}
}
