<?php

/**
 * El resumen de pagos del escritorio de WordPress.
 *
 * Este fichero estaba al 0 % (138 statements): nadie lo había tocado nunca. Y es de los que
 * enseñan números de dinero, así que un fallo aquí no rompe nada visible: da una cifra falsa con
 * toda la confianza. Lo que se prueba es la agregación (totales, pagos de hoy, mezcla de métodos,
 * últimos siete días), la caché y quién puede verlo.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Dashboard_Widget;
use Convoca\Gateway\CPT_Pago;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/Dashboard_Widget.php';

class DashboardWidgetTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__gw_transients'] = [];
        $GLOBALS['__gw_meta'] = [];
        $GLOBALS['__gw_get_col'] = [];
        $GLOBALS['__gw_results'] = [];
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => true];
        $GLOBALS['__gw_widgets'] = [];
        $GLOBALS['__gw_meta_cache'] = [];
        $GLOBALS['__gw_results_sql'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__gw_transients'],
            $GLOBALS['__gw_meta'],
            $GLOBALS['__gw_get_col'],
            $GLOBALS['__gw_results'],
            $GLOBALS['__gw_caps'],
            $GLOBALS['__gw_widgets'],
            $GLOBALS['__gw_meta_cache']
        );
    }

    private function pintar(): string
    {
        ob_start();
        (new Dashboard_Widget())->render_widget();

        return (string) ob_get_clean();
    }

    /**
     * Deja dos pagos cobrados: uno hoy con tarjeta y otro este mes con Bizum.
     */
    private function conDosPagos(): void
    {
        $GLOBALS['__gw_get_col'] = [101, 102];
        $GLOBALS['__gw_meta'] = [
            101 => [
                '_convoca_amount_cents' => '2500',
                '_convoca_method' => 'tarjeta',
                '_convoca_paid_at' => gmdate('Y-m-d H:i:s'),
            ],
            102 => [
                '_convoca_amount_cents' => '7500',
                '_convoca_method' => 'bizum',
                '_convoca_paid_at' => gmdate('Y-m-d H:i:s', strtotime('-3 days')),
            ],
        ];
    }

    // ── quién lo ve ────────────────────────────────────────────────────────────────────────

    public function test_sin_permiso_no_se_registra_el_widget(): void
    {
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => false];

        (new Dashboard_Widget())->register_widget();

        $this->assertArrayNotHasKey('convoca_gateway_payment_summary', $GLOBALS['__gw_widgets'], 'quien no ve pagos no ve el resumen');
    }

    public function test_con_permiso_el_widget_se_registra(): void
    {
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => true];

        (new Dashboard_Widget())->register_widget();

        $this->assertArrayHasKey('convoca_gateway_payment_summary', $GLOBALS['__gw_widgets'], 'el resumen es del escritorio');
    }

    // ── la agregación ─────────────────────────────────────────────────────────────────────

    public function test_sin_pagos_todo_a_cero_y_sin_barras(): void
    {
        $GLOBALS['__gw_get_col'] = [];

        $html = $this->pintar();

        $this->assertStringContainsString('Total este mes', $html);
        $this->assertStringContainsString('0,00', $html, 'sin pagos el total es cero, no vacío');
        $this->assertStringNotContainsString('NaN', $html, 'un cero no puede convertirse en NaN');
    }

    public function test_suma_los_importes_del_mes_y_cuenta_los_de_hoy(): void
    {
        $this->conDosPagos();

        $html = $this->pintar();

        // 2.500 + 7.500 = 100,00 €
        $this->assertStringContainsString('100,00', $html, 'el total del mes suma los dos pagos');
        $this->assertSame([101, 102], $GLOBALS['__gw_meta_cache'][0][1] ?? null, 'se precarga la meta de los pagos');
    }

    public function test_la_mezcla_de_metodos_se_calcula_en_porcentaje(): void
    {
        $this->conDosPagos();

        $html = $this->pintar();

        // Un pago de cada: 50 % y 50 %. Se comprueba CADA etiqueta, no un «50%» suelto: si solo
        // miro que aparezca el número, basta con que uno de los dos esté bien (lo destapó la
        // verificación en negativo, poniendo la tarjeta a cero y viendo la prueba verde).
        $this->assertStringContainsString('50% Tarjeta', $html, 'la tarjeta es la mitad');
        $this->assertStringContainsString('50% Bizum', $html, 'y Bizum la otra mitad');
    }

    public function test_los_ultimos_siete_dias_siempre_son_siete_filas(): void
    {
        $this->conDosPagos();
        // Las filas que devuelve la consulta de los siete días (doble de $wpdb->get_results).
        $GLOBALS['__gw_results'] = [
            (object) ['day' => gmdate('Y-m-d'), 'cnt' => 1, 'total' => 2500],
            (object) ['day' => gmdate('Y-m-d', strtotime('-3 days')), 'cnt' => 1, 'total' => 7500],
        ];

        $html = $this->pintar();

        // Siete filas aunque solo haya pagos en dos días: la gráfica no puede tener huecos.
        $this->assertSame(7, substr_count($html, 'class="conv-gateway-bar-container"'), 'siete días, siete barras (la del <style> no cuenta)');
    }

    public function test_un_pago_con_metodo_desconocido_no_rompe_los_porcentajes(): void
    {
        $GLOBALS['__gw_get_col'] = [101, 102];
        $GLOBALS['__gw_meta'] = [
            101 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'cripto', '_convoca_paid_at' => ''],
            102 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'tarjeta', '_convoca_paid_at' => ''],
        ];

        $html = $this->pintar();

        $this->assertStringContainsString('100% Tarjeta', $html, 'un método raro no suma en el total de métodos');
        $this->assertStringNotContainsString('NaN', $html);
    }

    // ── #114: estado vacío, todos los métodos y jerarquía de encabezados ──────────────────

    public function test_sin_pagos_en_la_semana_la_tabla_lo_dice(): void
    {
        $GLOBALS['__gw_get_col'] = [];

        $html = $this->pintar();

        $this->assertStringContainsString('Sin pagos en los últimos 7 días', $html, 'una tabla vacía sin explicación no dice nada');
        $this->assertStringNotContainsString('class="conv-gateway-bar-container"', $html, 'sin pagos no se pintan barras');
    }

    public function test_el_desglose_de_metodos_incluye_la_transferencia_y_cualquiera(): void
    {
        $GLOBALS['__gw_get_col'] = [101, 102, 103, 104];
        $GLOBALS['__gw_meta'] = [
            101 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'transferencia', '_convoca_paid_at' => ''],
            102 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'transferencia', '_convoca_paid_at' => ''],
            103 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'tarjeta', '_convoca_paid_at' => ''],
            104 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'any', '_convoca_paid_at' => ''],
        ];

        $html = $this->pintar();

        $this->assertStringContainsString('50% Transferencia', $html, 'la transferencia es la mitad de los cobros del mes');
        $this->assertStringContainsString('25% Tarjeta', $html);
        $this->assertStringContainsString('25% Cualquiera', $html, '«cualquier método» también es un método');
    }

    public function test_sin_pagos_este_mes_el_desglose_lo_dice(): void
    {
        $GLOBALS['__gw_get_col'] = [];

        $html = $this->pintar();

        $this->assertStringContainsString('Sin datos este mes', $html);
    }

    public function test_los_subtitulos_del_widget_son_h3(): void
    {
        $this->conDosPagos();

        $html = $this->pintar();

        $this->assertStringContainsString('<h3>Uso de Métodos (Mes)</h3>', $html);
        $this->assertStringContainsString('<h3>Evolución (7 días)</h3>', $html);
        $this->assertStringNotContainsString('<h4>', $html, 'dentro de un widget de h2 no se salta a h4');
    }

    // ── la caché ──────────────────────────────────────────────────────────────────────────

    public function test_si_hay_caché_no_se_consulta_la_base_de_datos(): void
    {
        $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'] = [
            'total_month' => 123456,
            'count_today' => 9,
            'count_month' => 12,
            'methods' => ['tarjeta_pct' => 75, 'bizum_pct' => 25],
            'last_7_days' => [],
        ];
        $GLOBALS['__gw_get_col'] = [999]; // si se consultara, saldría otro número

        $html = $this->pintar();

        $this->assertStringContainsString('1.234,56', $html, 'se usa lo cacheado');
        $this->assertStringContainsString('75%', $html);
    }

    public function test_sin_caché_el_resultado_se_guarda(): void
    {
        $this->conDosPagos();

        $this->pintar();

        $this->assertArrayHasKey('convoca_gateway_dashboard_stats', $GLOBALS['__gw_transients'], 'la primera vez se guarda para no repetir la consulta');
        $guardado = $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'];
        $this->assertSame(10000, $guardado['total_month']);
        $this->assertSame(2, $guardado['count_month']);
        $this->assertSame(1, $guardado['count_today'], 'solo uno de los dos pagos es de hoy');
    }

    // ── devoluciones parciales (gateway#21) ────────────────────────────────────────────────

    public function test_un_pago_con_devolucion_parcial_aporta_lo_que_queda(): void
    {
        $GLOBALS['__gw_get_col'] = [101];
        $GLOBALS['__gw_meta'] = [
            101 => [
                '_convoca_amount_cents' => '10000',
                '_convoca_refunded_cents' => '3000',
                '_convoca_status' => 'partially_refunded',
                '_convoca_method' => 'tarjeta',
                '_convoca_paid_at' => gmdate('Y-m-d H:i:s'),
            ],
        ];

        $html = $this->pintar();

        $this->assertStringContainsString('70,00', $html, '100 cobrados menos 30 devueltos aportan 70');
        $guardado = $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'];
        $this->assertSame(7000, $guardado['total_month']);
    }

    public function test_un_pago_devuelto_del_todo_no_aporta_al_total(): void
    {
        $GLOBALS['__gw_get_col'] = [102];
        $GLOBALS['__gw_meta'] = [
            102 => [
                '_convoca_amount_cents' => '7500',
                '_convoca_refunded_cents' => '7500',
                '_convoca_status' => 'refunded',
                '_convoca_method' => 'bizum',
                '_convoca_paid_at' => '',
            ],
        ];

        $html = $this->pintar();

        $this->assertStringContainsString('0,00', $html);
        $this->assertSame(0, $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats']['total_month']);
    }

    public function test_la_grafica_de_siete_dias_tambien_resta_lo_devuelto(): void
    {
        $this->conDosPagos();

        $this->pintar();

        $sql = end( $GLOBALS['__gw_results_sql'] );
        $this->assertStringContainsString( "IN ('paid', 'partially_refunded')", $sql, 'la devolución parcial sigue siendo un cobro' );
        $this->assertStringContainsString( 'GREATEST', $sql, 'el total del día resta lo devuelto' );
        $this->assertStringContainsString( '_convoca_refunded_cents', $sql );
    }

    public function test_cobrar_o_devolver_invalida_el_resumen(): void
    {
        $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'] = ['total_month' => 1];
        $GLOBALS['__gw_hooks'] = [];
        $widget = new Dashboard_Widget();

        $hooks = array_column($GLOBALS['__gw_hooks'], 0);
        $this->assertContains('convoca_gateway_payment_completed', $hooks);
        $this->assertContains('convoca_gateway_payment_refunded', $hooks);
        $this->assertNotContains('convoca_payment_completed', $hooks, 'no se escucha el nombre retirado');

        $widget->flush_cache(101);
        $this->assertArrayNotHasKey('convoca_gateway_dashboard_stats', $GLOBALS['__gw_transients'], 'el resumen no espera la hora de caché');
    }

    // ── los enlaces ───────────────────────────────────────────────────────────────────────

    // ── pagos demo de la pasarela externa (#124) ──────────────────────────────────────────

    public function test_un_pago_demo_no_suma_como_ingreso_del_mes_ni_en_el_reparto(): void
    {
        $hoy = gmdate('Y-m-d H:i:s');
        $GLOBALS['__gw_get_col'] = [101, 102, 103];
        $GLOBALS['__gw_meta'] = [
            101 => ['_convoca_amount_cents' => '2500', '_convoca_method' => 'tarjeta', '_convoca_paid_at' => $hoy],
            // Demo antiguo: `create_payment` dejó `any` y la marca `_ceg_demo=1`.
            102 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'any', '_ceg_demo' => '1', '_convoca_paid_at' => $hoy],
            // Demo actual: método `demo` sin marca propia.
            103 => ['_convoca_amount_cents' => '5000', '_convoca_method' => 'demo', '_convoca_paid_at' => $hoy],
        ];

        $html = $this->pintar();

        $guardado = $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'];
        $this->assertSame(2500, $guardado['total_month'], 'solo el pago real suma al total del mes');
        $this->assertSame(1, $guardado['count_month'], 'los pagos demo no cuentan como pagos del mes');
        $this->assertSame(1, $guardado['count_today'], 'los pagos demo no cuentan como pagos de hoy');
        $this->assertStringContainsString('100% Tarjeta', $html, 'el reparto por método es solo de pagos reales');
        $this->assertStringNotContainsString('Demo', $html, 'el widget no pinta métodos demo como ingreso');
        $this->assertStringNotContainsString('85,00', $html, 'el total no incluye los importes demo');
    }

    public function test_la_consulta_y_la_grafica_excluyen_los_pagos_demo(): void
    {
        $this->conDosPagos();

        $this->pintar();

        $sql = end($GLOBALS['__gw_results_sql']);
        $this->assertStringContainsString("md.meta_key = '_ceg_demo'", $sql, 'la gráfica de 7 días excluye la marca demo');
        $this->assertStringContainsString("mm.meta_key IN ('_convoca_method', '_convoca_payment_method')", $sql, 'y también el método demo');
        $this->assertStringContainsString("mm.meta_value = 'demo'", $sql);
    }

    public function test_solo_pagos_demo_dejan_el_widget_a_cero(): void
    {
        $GLOBALS['__gw_get_col'] = [102];
        $GLOBALS['__gw_meta'] = [
            102 => ['_convoca_amount_cents' => '1000', '_convoca_method' => 'demo', '_ceg_demo' => '1', '_convoca_paid_at' => gmdate('Y-m-d H:i:s')],
        ];

        $html = $this->pintar();

        $guardado = $GLOBALS['__gw_transients']['convoca_gateway_dashboard_stats'];
        $this->assertSame(0, $guardado['total_month']);
        $this->assertSame(0, $guardado['count_month']);
        $this->assertSame(0, $guardado['count_today']);
        $this->assertStringContainsString('0,00', $html);
        $this->assertStringContainsString('Sin datos este mes', $html);
    }

    public function test_el_widget_lleva_al_listado_y_a_los_ajustes(): void
    {
        $GLOBALS['__gw_get_col'] = [];

        $html = $this->pintar();

        $this->assertStringContainsString('page=conv-gateway-payments', $html);
        $this->assertStringContainsString('page=conv-gateway-settings', $html);
    }
}
