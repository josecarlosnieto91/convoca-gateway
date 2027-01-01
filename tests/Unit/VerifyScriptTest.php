<?php
/**
 * `composer verify` en verde y dentro de los gates (#100).
 *
 * El script declarado en composer.json llevaba en rojo desde los refactors (buscaba literales en
 * el fichero donde ya no viven) y no lo ejecutaba nadie: ni Makefile ni CI.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class VerifyScriptTest extends TestCase {

	private function raiz(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * El script sale 0.
	 */
	public function test_composer_verify_esta_en_verde(): void {
		exec( 'php ' . escapeshellarg( $this->raiz() . '/tests/verify-admin-record-actions.php' ) . ' 2>&1', $salida, $rc );

		$this->assertSame( 0, $rc, implode( "\n", $salida ) );
	}

	/**
	 * El gate local lo ejecuta.
	 */
	public function test_make_test_ejecuta_verify(): void {
		$make = (string) file_get_contents( $this->raiz() . '/Makefile' );

		$this->assertMatchesRegularExpression( '/^test:\n(	.*\n?)*	composer verify/m', $make, 'make test tiene que ejecutar la verificación' );
	}

	/**
	 * El CI lo ejecuta.
	 */
	public function test_el_ci_ejecuta_verify(): void {
		$ci = (string) file_get_contents( $this->raiz() . '/.github/workflows/ci.yml' );

		$this->assertStringContainsString( 'composer verify', $ci );
	}
}
