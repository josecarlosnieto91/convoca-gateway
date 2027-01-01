<?php
/**
 * Contraste AA en el frontend y en el admin (#111).
 *
 * El tema redefine `--conv-accent` a naranja y el importe/el concepto quedaban en 2,34:1. Los
 * colores propios (diagnóstico, «∞ Nunca», pie del recibo) también estaban por debajo de 4,5:1.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class ContrasteAaTest extends TestCase {

	private function raiz(): string {
		return dirname( __DIR__, 2 );
	}

	public function test_el_importe_y_el_destaque_no_heredan_el_acento_del_tema(): void {
		$css = (string) file_get_contents( $this->raiz() . '/assets/css/gateway.css' );

		$this->assertMatchesRegularExpression( '/(?m)^\.conv-highlight\s*\{[^}]*color:\s*#8a6500/i', $css, 'el destaque con el color literal del plugin' );
		$this->assertMatchesRegularExpression( '/(?m)^\.conv-amount\s*\{[^}]*color:\s*#8a6500/i', $css, 'el importe del enlace con el color literal del plugin' );
		$this->assertMatchesRegularExpression( '/(?m)^\.conv-payment-wrapper--compacto\s+\.conv-amount\s*\{[^}]*color:\s*#8a6500/i', $css );
	}

	public function test_el_importe_no_depende_de_un_token_que_el_tema_puede_pisar(): void {
		$css = (string) file_get_contents( $this->raiz() . '/assets/css/gateway.css' );

		// `convoca-theme/style.css` redefine --conv-highlight a #ffab00 y se carga después de
		// gateway.css: cualquier regla del importe que use ese token acaba en 1,89:1 / 1,84:1 (#111).
		$this->assertDoesNotMatchRegularExpression(
			'/color:\s*var\(--conv-highlight\)/',
			$css,
			'ninguna regla del plugin puede depender de --conv-highlight: el tema lo sobrescribe'
		);
	}

	public function test_textos_secundarios_del_front_sin_opacidad_ni_gris_claro(): void {
		$css = (string) file_get_contents( $this->raiz() . '/assets/css/gateway.css' );

		$this->assertMatchesRegularExpression( '/\.conv-back-link\s*\{[^}]*color:\s*#50575e/', $css, '«Volver» dejaba de leerse en 3,54:1' );
		$this->assertMatchesRegularExpression( '/\.conv-privacy-note\s*\{[^}]*opacity:\s*1/', $css );
		$this->assertMatchesRegularExpression( '/\.conv-privacy-note\s*\{[^}]*color:\s*#50575e/', $css );
		$this->assertMatchesRegularExpression( '/\.conv-help\s*\{[^}]*color:\s*#50575e/', $css );
		$this->assertStringNotContainsString( 'color: #999;', $css );
	}

	public function test_el_admin_usa_colores_con_contraste(): void {
		$settings = (string) file_get_contents( $this->raiz() . '/includes/Admin_Settings.php' );

		$this->assertStringNotContainsString( 'color: #46b450', $settings, 'verde claro sobre blanco no llega a AA' );
		$this->assertStringNotContainsString( 'color: #f56e28', $settings, 'naranja sobre blanco no llega a AA' );
		$this->assertStringNotContainsString( 'color: #dc3232', $settings );
		$this->assertMatchesRegularExpression( '/\.conv-gateway-fix-info[^}]*color:\s*#50575e/', $settings, 'el consejo del diagnóstico va en tono neutro y con contraste' );
		$this->assertMatchesRegularExpression( '/\.conv-gateway-badge--ok[^}]*color:\s*#0a7c3f/', $settings );
	}

	public function test_nunca_caduca_legible_y_pie_del_recibo_con_contraste(): void {
		$links  = (string) file_get_contents( $this->raiz() . '/includes/Admin_Links.php' );
		$recibo = (string) file_get_contents( $this->raiz() . '/includes/Receipt_View.php' );

		$this->assertStringNotContainsString( '#00a32a', $links );
		$this->assertStringContainsString( '#0a7c3f', $links );
		$this->assertStringNotContainsString( '#9ca3af', $recibo );
		$this->assertMatchesRegularExpression( '/\.pie\s*\{[^}]*color:\s*#50575e/', $recibo );
	}
}
