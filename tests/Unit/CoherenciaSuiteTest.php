<?php
/**
 * Coherencia de la suite: menús = pantallas, capturas propias, changelog al día y catálogo inglés completo (#120).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Generador;
use Convoca\Gateway\Admin_Links;
use Convoca\Gateway\Admin_Payments;
use Convoca\Gateway\Admin_Settings;
use PHPUnit\Framework\TestCase;

final class CoherenciaSuiteTest extends TestCase {

	private function raiz(): string {
		return dirname( __DIR__, 2 );
	}

	protected function setUp(): void {
		$GLOBALS['__gw_options']  = array();
		$GLOBALS['__gw_caps']     = array( 'manage_options' => true, 'convoca_view_payments' => true, 'convoca_manage_payments' => true );
		$GLOBALS['__gw_menus']    = array();
		$GLOBALS['__gw_submenus'] = array();
		$GLOBALS['__gw_meta']     = array();
		$GLOBALS['__gw_posts']    = array();
		$_GET                     = array();
		$_POST                    = array();
		$_REQUEST                 = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_options'], $GLOBALS['__gw_caps'], $GLOBALS['__gw_menus'], $GLOBALS['__gw_submenus'], $GLOBALS['__gw_meta'], $GLOBALS['__gw_posts'] );
		$_GET = array();
	}

	public function test_los_menus_se_llaman_como_su_pantalla(): void {
		( new Admin_Payments() )->add_menu();
		$this->assertSame( 'Pagos Convoca', $GLOBALS['__gw_submenus']['conv-gateway-payments']['menu_title'] );

		$GLOBALS['__gw_submenus'] = array();
		( new Admin_Generador() )->add_menu();
		$this->assertSame( 'Generador de Enlaces de Pago', $GLOBALS['__gw_submenus']['conv-gateway-generador']['menu_title'] );
		$this->assertSame( 'Enlaces de Pago Generados', $GLOBALS['__gw_submenus']['conv-gateway-links']['menu_title'] );

		$GLOBALS['__gw_submenus'] = array();
		( new Admin_Settings() )->add_menu();
		$this->assertSame( 'Ajustes del TPV', $GLOBALS['__gw_submenus']['conv-gateway-settings']['menu_title'] );
	}

	public function test_los_h1_coinciden_con_el_menu(): void {
		$_GET = array( 'tab' => 'general' );
		ob_start();
		( new Admin_Settings() )->render_page();
		$ajustes = (string) ob_get_clean();
		$this->assertStringContainsString( '>Ajustes del TPV</h1>', $ajustes );

		$_POST = array();
		ob_start();
		( new Admin_Generador() )->render_page();
		$generador = (string) ob_get_clean();
		$this->assertStringContainsString( '>Generador de Enlaces de Pago</h1>', $generador );

		$_GET = array();
		ob_start();
		( new Admin_Payments() )->render_page();
		$pagos = (string) ob_get_clean();
		$this->assertStringContainsString( '>Pagos Convoca</h1>', $pagos );

		ob_start();
		( new Admin_Links() )->render_page();
		$enlaces = (string) ob_get_clean();
		$this->assertStringContainsString( '>Enlaces de Pago Generados</h1>', $enlaces );
	}

	public function test_el_readme_usa_capturas_propias(): void {
		$readme = (string) file_get_contents( $this->raiz() . '/README.md' );

		$this->assertStringNotContainsString( 'convoca-miembros-v4.png', $readme, 'las capturas eran de otros plugins' );
		$this->assertStringNotContainsString( 'convoca-turnos-v4.png', $readme );

		preg_match_all( '/!\[[^\]]*\]\(([^)]+)\)/', $readme, $m );
		$propias = array_filter( $m[1], static fn( $ruta ) => str_contains( $ruta, 'assets-wporg/screenshots/' ) );
		$this->assertGreaterThanOrEqual( 3, count( $propias ), 'el README muestra capturas del gateway' );

		foreach ( $propias as $ruta ) {
			$this->assertFileExists( $this->raiz() . '/' . $ruta, 'la captura referenciada existe en el repo' );
		}
	}

	public function test_el_changelog_de_readme_txt_esta_al_dia(): void {
		$cabecera = (string) file_get_contents( $this->raiz() . '/convoca-gateway.php' );
		preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $cabecera, $m );
		$version = $m[1] ?? '';
		$this->assertNotSame( '', $version );

		$readme = (string) file_get_contents( $this->raiz() . '/readme.txt' );

		$this->assertStringContainsString( '= ' . $version . ' =', $readme, 'el changelog de readme.txt no llega a la versión actual' );
		$this->assertMatchesRegularExpression( '/^Stable tag:\s*' . preg_quote( $version, '/' ) . '\s*$/m', $readme );
	}

	/**
	 * @return array<int, string>
	 */
	private function msgids( string $fichero ): array {
		$ids     = array();
		$actual  = null;
		$leyendo = false;

		foreach ( file( $fichero, FILE_IGNORE_NEW_LINES ) as $linea ) {
			if ( str_starts_with( $linea, 'msgid ' ) ) {
				if ( null !== $actual ) {
					$ids[] = $actual;
				}
				$actual  = stripcslashes( substr( $linea, 6, -1 ) );
				$leyendo = true;
				continue;
			}
			if ( str_starts_with( $linea, 'msgid_plural ' ) || str_starts_with( $linea, 'msgstr' ) || str_starts_with( $linea, 'msgctxt ' ) ) {
				$leyendo = false;
				continue;
			}
			if ( $leyendo && null !== $actual && preg_match( '/^"(.*)"$/', $linea, $m ) ) {
				$actual .= stripcslashes( $m[1] );
			}
		}
		if ( null !== $actual ) {
			$ids[] = $actual;
		}

		return array_values( array_unique( array_filter( $ids, static fn( $s ) => '' !== $s ) ) );
	}

	public function test_el_po_tiene_todas_las_cadenas_del_pot(): void {
		$pot = $this->msgids( $this->raiz() . '/languages/convoca-gateway.pot' );
		$po  = $this->msgids( $this->raiz() . '/languages/convoca-gateway-en_US.po' );

		$faltan = array_values( array_diff( $pot, $po ) );

		$this->assertSame(
			array(),
			$faltan,
			'faltan ' . count( $faltan ) . ' cadenas del .pot en el .po: ' . implode( ' | ', array_slice( $faltan, 0, 5 ) )
		);
	}
}
