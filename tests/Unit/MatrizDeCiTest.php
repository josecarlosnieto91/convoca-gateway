<?php
/**
 * La matriz de PHPUnit del CI cubre lo que el producto declara y ejecuta (#102).
 *
 * El plugin declara `Requires PHP: 8.2` y el entorno de producto corre PHP 8.5; la matriz solo
 * probaba 8.2 y 8.3, así que un fallo en 8.4/8.5 solo se veía en local.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class MatrizDeCiTest extends TestCase {

	/**
	 * El job `test` de ci.yml ejecuta PHPUnit en 8.2, 8.3, 8.4 y 8.5.
	 */
	public function test_la_matriz_de_phpunit_cubre_8_2_a_8_5(): void {
		$ci = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/ci.yml' );

		$this->assertMatchesRegularExpression( "/php:\s*\[\s*'8\.2'\s*,\s*'8\.3'\s*,\s*'8\.4'\s*,\s*'8\.5'\s*\]/", $ci, 'la matriz de PHPUnit del CI tiene que incluir 8.4 y 8.5' );
	}
}
