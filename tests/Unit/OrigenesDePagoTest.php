<?php
/**
 * Un solo mapa de orígenes de pago para columna, filtro y ficha (#107).
 *
 * En el sitio de desarrollo los 65 pagos eran del origen legacy `socios`: la columna escupía el
 * slug crudo, el filtro «Socio/a» (`members`) no encontraba ninguno y `manual` no existía en el
 * desplegable. Columna, filtro y ficha tienen que salir del mismo mapa.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Payments;
use Convoca\Gateway\Admin_Payments_Detail;
use Convoca\Gateway\CPT_Pago;
use PHPUnit\Framework\TestCase;

final class OrigenesDePagoTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_meta']      = array();
		$GLOBALS['__gw_posts']     = array();
		$GLOBALS['__gw_caps']      = array( 'convoca_view_payments' => true, 'manage_options' => true );
		$GLOBALS['__gw_options']   = array();
		$GLOBALS['__gw_hooks']     = array();
		$GLOBALS['__gw_menus']     = array();
		$GLOBALS['__gw_submenus']  = array();
		$GLOBALS['__gw_actions']   = array();
		$GLOBALS['__gw_busquedas'] = array();
		$GLOBALS['__gw_paginacion'] = array();
		$_GET = array();
		\WP_Query::$ultimo = array();
	}

	protected function tearDown(): void {
		$_GET = array();
		\WP_Query::$ultimo = array();
	}

	/**
	 * El origen legacy `socios` y el actual `members` tienen la misma etiqueta legible.
	 */
	public function test_los_origenes_conocidos_tienen_etiqueta_legible(): void {
		$this->assertSame( 'Socio/a', CPT_Pago::origin_label( 'members' ) );
		$this->assertSame( 'Socio/a', CPT_Pago::origin_label( 'socios' ), 'el legacy no puede salir en crudo' );
		$this->assertSame( 'Formulario web', CPT_Pago::origin_label( 'manual' ) );
		$this->assertNotSame( 'link_payment', CPT_Pago::origin_label( 'link_payment' ), 'una plantilla no enseña su slug interno' );
	}

	/**
	 * El desplegable del filtro usa el mismo mapa: mismas claves y mismas etiquetas que la columna.
	 */
	public function test_el_filtro_de_origen_usa_el_mismo_mapa_que_la_columna(): void {
		ob_start();
		$reflejo = new \ReflectionMethod( Admin_Payments::class, 'extra_tablenav' );
		$reflejo->invoke( new Admin_Payments(), 'top' );
		$html = (string) ob_get_clean();

		foreach ( array( 'enroll', 'members', 'manual', 'enlace', 'donativo', 'courses' ) as $origen ) {
			$etiqueta = CPT_Pago::origin_label( $origen );
			$this->assertStringContainsString( '<option value="' . $origen . '"', $html, "falta el origen {$origen} en el filtro" );
			$this->assertStringContainsString( '>' . esc_html( $etiqueta ) . '</option>', $html, "la etiqueta de {$origen} no coincide con la columna" );
		}
	}

	/**
	 * Filtrar por «Socio/a» busca también el slug legacy `socios`.
	 */
	public function test_filtrar_por_socio_encuentra_tambien_el_legacy_socios(): void {
		$_GET = array( 'origin_filter' => 'members' );

		$args = Admin_Payments::consulta( $_GET );

		$condicion = null;
		foreach ( (array) $args['meta_query'] as $c ) {
			if ( is_array( $c ) && ( $c['key'] ?? '' ) === '_convoca_origin' ) {
				$condicion = $c;
			}
		}

		$this->assertNotNull( $condicion, 'el filtro de origen entra en la consulta' );
		$this->assertSame( 'IN', $condicion['compare'] ?? '' );
		$this->assertSame( array( 'members', 'socios' ), (array) $condicion['value'] );
	}

	/**
	 * La ficha pinta la etiqueta, no el slug crudo.
	 */
	public function test_la_ficha_muestra_la_etiqueta_del_origen(): void {
		$metodo = new \ReflectionMethod( Admin_Payments_Detail::class, 'filas_base' );
		$html   = (string) $metodo->invoke(
			new Admin_Payments_Detail(),
			array(
				'order_id'   => 'PED-1',
				'status'     => 'paid',
				'origin'     => 'socios',
				'origin_id'  => 366,
				'method'     => 'transferencia',
			)
		);

		$this->assertStringContainsString( 'Socio/a', $html );
		$this->assertStringNotContainsString( '>socios<', $html, 'la ficha no enseña el slug interno' );
		$this->assertStringContainsString( 'Transferencia', $html );
	}
}
