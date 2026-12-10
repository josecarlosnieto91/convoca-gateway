<?php
/**
 * Las tarjetas de método de pago se leen en modo oscuro (gateway#91).
 *
 * `gateway.css` fijaba fondo claro y texto oscuro con `!important`, así que en `.dark-mode` quedaban
 * dos recuadros blancos flotando. El color pasa a variables con respaldo y hay bloque oscuro.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Modo oscuro de las tarjetas.
 */
final class TarjetasModoOscuroTest extends TestCase {

	/**
	 * Hoja del plugin.
	 *
	 * @return string
	 */
	private function css(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fichero local del repo.
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/gateway.css' );
	}

	/**
	 * Sin `!important` en el color: además de romper el modo oscuro, impedía corregirlo desde el tema.
	 */
	public function test_el_color_ya_no_es_important(): void {
		$this->assertStringNotContainsString( 'color: #333 !important', $this->css() );
	}

	/**
	 * Los colores salen de variables con respaldo.
	 */
	public function test_los_colores_usan_variables_con_respaldo(): void {
		$css = $this->css();

		$this->assertStringContainsString( 'var(--conv-card-bg, #fafafa)', $css );
		$this->assertStringContainsString( 'var(--conv-card-text, #333)', $css );
		$this->assertStringContainsString( 'var(--conv-card-border, #eee)', $css );
	}

	/**
	 * Y hay bloque de modo oscuro con fondo, borde y texto claros.
	 */
	public function test_hay_bloque_de_modo_oscuro(): void {
		$css = $this->css();

		$this->assertMatchesRegularExpression( '/\.dark-mode \{[^}]*--conv-card-bg:/s', $css );
		$this->assertMatchesRegularExpression( '/\.dark-mode \{[^}]*--conv-card-text:\s*#F4F6F8/s', $css, 'texto claro' );
		$this->assertMatchesRegularExpression( '/\.dark-mode \{[^}]*--conv-card-border:/s', $css, 'borde visible' );
	}
}
