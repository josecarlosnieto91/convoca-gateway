<?php
/**
 * El widget de pagos pendientes no pinta enlaces vacíos (gateway#92).
 *
 * `pago` no es un CPT público: `get_edit_post_link()` devuelve vacío y la fila salía con
 * `<a href="">`, que recargaba el escritorio. El detalle propio sí existe.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Enlaces del widget.
 */
final class WidgetPendientesEnlacesTest extends TestCase {

	/**
	 * Fuente del widget.
	 *
	 * @return string
	 */
	private function fuente(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fichero local del repo.
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Pending_Payments.php' );
	}

	/**
	 * Hay respaldo al detalle del pago cuando WordPress no da enlace.
	 */
	public function test_el_enlace_tiene_respaldo_al_detalle(): void {
		$src = $this->fuente();

		$this->assertStringContainsString( "(string) get_edit_post_link( \$id )", $src );
		$this->assertStringContainsString( "'' === \$enlace", $src, 'se detecta el vacío' );
		$this->assertStringContainsString( 'admin.php?page=conv-gateway-payments-detail&id=', $src, 'con el detalle propio' );
	}

	/**
	 * Sin enlace no hay `<a>`: el nombre va como texto.
	 */
	public function test_sin_enlace_el_nombre_va_como_texto(): void {
		$src = $this->fuente();

		$this->assertStringContainsString( "? '<a href=\"' . esc_url( \$enlace )", $src, 'enlace sólo si lo hay' );
		$this->assertStringContainsString( ": '<strong>' . esc_html( \$nombre )", $src, 'y texto si no' );
	}
}
