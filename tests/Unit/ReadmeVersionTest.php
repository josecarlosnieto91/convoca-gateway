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
	}
}
