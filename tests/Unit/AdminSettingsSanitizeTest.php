<?php

/**
 * El saneado de los ajustes del TPV: la última puerta antes de guardar cómo se cobra.
 *
 * `Admin_Settings` tenía 1 de 625 statements cubiertos. El método que importa es `sanitize()`:
 * por ahí pasa el código de comercio, el terminal, el entorno, el IBAN y la clave secreta de
 * Redsys. Una clave mal guardada no da error en pantalla: da cobros que fallan en producción.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Settings;
use Convoca\Gateway\Redsys_Client;
use Convoca\Gateway\Tests\License_Manager_Doble;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/Admin_Settings.php';

class AdminSettingsSanitizeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__gw_options'] = [];
        $GLOBALS['__gw_settings_errors'] = [];
        // El caso del candado deja el filtro puesto: sin limpiarlo, el resto de la clase se
        // ejecuta como si la instalación estuviera bloqueada.
        unset($GLOBALS['__gw_filtros']['convoca_gateway_settings_locked']);
        License_Manager_Doble::$pro = false;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__gw_options'], $GLOBALS['__gw_settings_errors']);
        License_Manager_Doble::$pro = false;
    }

    private function ajustes(): Admin_Settings
    {
        return new Admin_Settings();
    }

    private function errores(): array
    {
        return array_column($GLOBALS['__gw_settings_errors'] ?? [], 'code');
    }

    private function campoDeAjuste(string $clave, string $etiqueta): string
    {
        ob_start();
        (new \ReflectionMethod(Admin_Settings::class, 'render_form_field'))
            ->invoke(new Admin_Settings(), $clave, ['label' => $etiqueta, 'type' => 'number']);

        return (string) ob_get_clean();
    }

    // ── aviso de privacidad del formulario ───────────────────────────────────────────────

    /**
     * El texto RGPD de la entidad se guarda. Se pintaba pero no se devolvía en el saneado, así que
     * el formulario seguía con el genérico y el diagnóstico avisaba de algo irresoluble (gateway#77).
     */
    public function test_el_texto_de_privacidad_se_guarda(): void
    {
        $guardado = $this->ajustes()->sanitize([
            '_tab'             => 'privacidad',
            'privacidad_texto' => "Responsable: Asociación Ñandú.\nFinalidad: gestión del pago.",
        ]);

        $this->assertSame(
            "Responsable: Asociación Ñandú.\nFinalidad: gestión del pago.",
            $guardado['privacidad_texto']
        );
    }

    public function test_el_enlace_de_privacidad_se_guarda(): void
    {
        $guardado = $this->ajustes()->sanitize([
            '_tab'          => 'privacidad',
            'privacidad_url' => 'https://ejemplo.test/privacidad',
        ]);

        $this->assertSame('https://ejemplo.test/privacidad', $guardado['privacidad_url']);
    }

    public function test_un_enlace_de_privacidad_peligroso_se_limpia(): void
    {
        $guardado = $this->ajustes()->sanitize([
            '_tab'          => 'privacidad',
            'privacidad_url' => 'javascript:alert(1)',
        ]);

        $this->assertSame('', $guardado['privacidad_url'], 'esc_url_raw no admite javascript:');
    }

    public function test_guardar_otra_pestana_conserva_el_aviso(): void
    {
        update_option('convoca_gateway_settings', [
            'privacidad_texto' => 'Texto ya guardado',
            'privacidad_url'   => 'https://ejemplo.test/privacidad',
        ]);

        $guardado = $this->ajustes()->sanitize(['_tab' => 'general', 'terminal' => '002']);

        $this->assertSame('Texto ya guardado', $guardado['privacidad_texto'], 'guardar otra pestaña no lo borra');
        $this->assertSame('https://ejemplo.test/privacidad', $guardado['privacidad_url']);
    }

    // ── código de comercio y terminal ─────────────────────────────────────────────────────

    public function test_un_codigo_de_comercio_que_no_son_nueve_digitos_se_rechaza(): void
    {
        $this->ajustes()->sanitize(['merchant_code' => '12345']);

        $this->assertContains('convoca_gateway_validation', $this->errores(), 'un FUC de cinco dígitos no vale');
    }

    public function test_un_codigo_de_comercio_de_nueve_digitos_pasa(): void
    {
        $this->ajustes()->sanitize(['merchant_code' => '123456789']);

        $this->assertNotContains('convoca_gateway_validation', $this->errores());
    }

    public function test_el_terminal_admite_de_uno_a_tres_digitos(): void
    {
        $this->ajustes()->sanitize(['terminal' => '001']);
        $this->assertNotContains('convoca_gateway_validation', $this->errores());

        $GLOBALS['__gw_settings_errors'] = [];
        $this->ajustes()->sanitize(['terminal' => '0001']);
        $this->assertContains('convoca_gateway_validation', $this->errores(), 'cuatro dígitos no son un terminal');
    }

    public function test_sin_terminal_se_queda_el_uno_por_defecto(): void
    {
        $salida = $this->ajustes()->sanitize([]);

        $this->assertSame('001', $salida['terminal'], 'sin dato, el terminal de fábrica');
    }

    // ── entorno y método ──────────────────────────────────────────────────────────────────

    public function test_un_entorno_inventado_cae_a_pruebas(): void
    {
        $salida = $this->ajustes()->sanitize(['environment' => 'produccion-real']);

        $this->assertSame('test', $salida['environment'], 'nunca se pone en producción por accidente');
    }

    public function test_el_entorno_de_produccion_se_respeta_si_se_pide(): void
    {
        $this->assertSame('production', $this->ajustes()->sanitize(['environment' => 'production'])['environment']);
    }

    public function test_un_metodo_por_defecto_inventado_cae_a_cualquiera(): void
    {
        $this->assertSame('any', $this->ajustes()->sanitize(['default_method' => 'bitcoin'])['default_method']);
        $this->assertSame('bizum', $this->ajustes()->sanitize(['default_method' => 'bizum'])['default_method']);
    }

    // ── IBAN ──────────────────────────────────────────────────────────────────────────────

    public function test_un_iban_bien_escrito_se_acepta_aunque_venga_con_espacios(): void
    {
        $this->ajustes()->sanitize(['iban' => 'es91 2100 0418 4502 0005 1332']);

        $this->assertNotContains('convoca_gateway_validation', $this->errores(), 'el IBAN español con espacios es válido');
    }

    public function test_un_iban_imposible_se_rechaza(): void
    {
        $this->ajustes()->sanitize(['iban' => 'ES91']);

        $this->assertContains('convoca_gateway_validation', $this->errores());
    }

    public function test_un_iban_vacio_no_es_un_error(): void
    {
        $this->ajustes()->sanitize(['iban' => '']);

        $this->assertNotContains('convoca_gateway_validation', $this->errores(), 'no tener IBAN no es un error');
    }

    // ── la clave secreta: lo que de verdad duele ──────────────────────────────────────────

    public function test_sin_clave_nueva_se_conserva_la_guardada(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['secret_key' => 'cifrada-vieja'];

        $salida = $this->ajustes()->sanitize(['secret_key' => '']);

        $this->assertSame('cifrada-vieja', $salida['secret_key'], 'guardar la pantalla sin tocar la clave no puede borrarla');
    }

    public function test_una_clave_corta_avisa(): void
    {
        $this->ajustes()->sanitize(['secret_key' => 'corta']);

        $this->assertContains('convoca_gateway_secret_short', $this->errores(), 'menos de 16 caracteres no es una clave');
    }

    public function test_una_clave_buena_se_guarda_cifrada_y_no_en_claro(): void
    {
        $clave  = 'clave-secreta-de-pruebas-123456';
        $salida = $this->ajustes()->sanitize(['secret_key' => $clave]);

        $this->assertNotSame($clave, $salida['secret_key'], 'la clave no puede quedar en claro en la base de datos');
        $this->assertNotSame('', $salida['secret_key']);
        $this->assertSame(0, substr_count($salida['secret_key'], $clave), 'ni contenida dentro');
    }

    // ── el ajuste que depende de la licencia ─────────────────────────────────────────────

    public function test_sin_licencia_pro_el_ajuste_de_recibos_conserva_lo_que_hubiera(): void
    {
        License_Manager_Doble::$pro = false;
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['auto_receipt_fees' => '0'];

        $salida = $this->ajustes()->sanitize([]);

        $this->assertSame('0', $salida['auto_receipt_fees'], 'el campo ni se pinta: no se puede apagar por guardar otra cosa');
    }

    public function test_con_licencia_pro_el_ajuste_de_recibos_hace_caso_al_formulario(): void
    {
        License_Manager_Doble::$pro = true;

        $this->assertSame('1', $this->ajustes()->sanitize(['_tab' => 'general', 'auto_receipt_fees' => '1'])['auto_receipt_fees']);
        $this->assertSame('0', $this->ajustes()->sanitize(['_tab' => 'general'])['auto_receipt_fees'], 'desmarcado es 0');
    }

    // ── plazos ───────────────────────────────────────────────────────────────────────────

    public function test_opcion_sin_claves_guarda_los_plazos_por_defecto(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['terminal' => '001'];

        $salida = $this->ajustes()->sanitize(['_tab' => 'general']);

        $this->assertSame(7, $salida['link_expiry_days'], 'sin clave guardada, 7 días por defecto y no 1 (#123)');
        $this->assertSame(24, $salida['link_expiry_notice_hours'], 'sin clave guardada, 24 h de aviso y no 1');
    }

    public function test_campo_vacio_o_cero_cae_al_default(): void
    {
        $vacios = $this->ajustes()->sanitize([
            '_tab'                     => 'general',
            'link_expiry_days'         => '',
            'link_expiry_notice_hours' => '',
        ]);

        $this->assertSame(7, $vacios['link_expiry_days'], 'un campo vacío no deja 1 día');
        $this->assertSame(24, $vacios['link_expiry_notice_hours'], 'ni 1 hora de aviso');

        $ceros = $this->ajustes()->sanitize(['link_expiry_days' => 0, 'link_expiry_notice_hours' => 0]);

        $this->assertSame(7, $ceros['link_expiry_days'], 'un enlace que caduca en cero días no existe: default 7');
        $this->assertSame(24, $ceros['link_expiry_notice_hours'], 'default 24 h');
    }

    public function test_los_plazos_personalizados_se_conservan(): void
    {
        $salida = $this->ajustes()->sanitize(['link_expiry_days' => 10, 'link_expiry_notice_hours' => 48]);

        $this->assertSame(10, $salida['link_expiry_days']);
        $this->assertSame(48, $salida['link_expiry_notice_hours']);
    }

    public function test_guardar_correos_no_toca_los_plazos_guardados(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'link_expiry_days'         => 10,
            'link_expiry_notice_hours' => 48,
        ];

        $salida = $this->ajustes()->sanitize(['_tab' => 'emails', 'email_success_subject' => 'Nuevo asunto']);

        $this->assertSame(10, $salida['link_expiry_days'], 'guardar Correos no toca la caducidad');
        $this->assertSame(48, $salida['link_expiry_notice_hours'], 'ni el aviso previo');
    }

    public function test_el_formulario_muestra_el_valor_efectivo_si_faltan_las_claves(): void
    {
        $this->assertMatchesRegularExpression('/value="7"/', $this->campoDeAjuste('link_expiry_days', 'Caducidad por defecto (días)'));
        $this->assertMatchesRegularExpression('/value="24"/', $this->campoDeAjuste('link_expiry_notice_hours', 'Aviso previo (horas)'));
    }

    public function test_el_formulario_muestra_los_plazos_guardados(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'link_expiry_days'         => 10,
            'link_expiry_notice_hours' => 48,
        ];

        $this->assertMatchesRegularExpression('/value="10"/', $this->campoDeAjuste('link_expiry_days', 'Caducidad por defecto (días)'));
        $this->assertMatchesRegularExpression('/value="48"/', $this->campoDeAjuste('link_expiry_notice_hours', 'Aviso previo (horas)'));
    }

    // ── casillas ─────────────────────────────────────────────────────────────────────────

    public function test_las_casillas_ausentes_son_cero(): void
    {
        // Desde la pestaña que pinta la casilla (General), ausente = desmarcada.
        $salida = $this->ajustes()->sanitize(['_tab' => 'general']);

        $this->assertSame('0', $salida['email_confirmation']);
        $this->assertArrayNotHasKey('recurring_enabled', $salida, 'La recurrencia retirada no se guarda (#26).');
    }

    public function test_guardar_correos_conserva_el_aviso_de_confirmacion(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'email_confirmation'    => '1',
            'email_success_subject' => 'Asunto viejo',
        ];

        $salida = $this->ajustes()->sanitize([
            '_tab'                  => 'emails',
            'email_success_subject' => 'Asunto nuevo',
        ]);

        $this->assertSame('1', $salida['email_confirmation'], 'La casilla vive en General: guardar Correos no la apaga.');
        $this->assertSame('Asunto nuevo', $salida['email_success_subject']);
    }

    public function test_guardar_general_puede_activar_y_desactivar_el_aviso_de_confirmacion(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['email_confirmation' => '0'];

        $activado = $this->ajustes()->sanitize([
            '_tab'               => 'general',
            'email_confirmation' => '1',
        ]);
        $this->assertSame('1', $activado['email_confirmation'], 'General sí puede activarlo.');

        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['email_confirmation' => '1'];
        $desactivado = $this->ajustes()->sanitize([
            '_tab'          => 'general',
            'merchant_code' => '123456789',
        ]);
        $this->assertSame('0', $desactivado['email_confirmation'], 'Desmarcada en General es 0.');
    }

    public function test_las_casillas_marcadas_son_uno(): void
    {
        $salida = $this->ajustes()->sanitize(['email_confirmation' => '1', 'recurring_enabled' => '1']);

        $this->assertSame('1', $salida['email_confirmation']);
        $this->assertArrayNotHasKey('recurring_enabled', $salida, 'Aunque llegue en el POST, no se guarda.');
    }

    // ── el aviso de la clave que no se pudo descifrar ────────────────────────────────────

    public function test_el_aviso_de_clave_ilegible_solo_sale_cuando_toca(): void
    {
        ob_start();
        $this->ajustes()->secret_key_warning();
        $sin_aviso = (string) ob_get_clean();
        $this->assertSame('', $sin_aviso, 'sin problema no se avisa de nada');

        $GLOBALS['__gw_options']['convoca_gateway_secret_needs_reentry'] = true;
        ob_start();
        $this->ajustes()->secret_key_warning();
        $con_aviso = (string) ob_get_clean();

        $this->assertStringContainsString('vuelve a introducir la clave secreta', $con_aviso);
        $this->assertStringContainsString('page=conv-gateway-settings', $con_aviso, 'el aviso lleva a donde se arregla');
    }

    // ── instalación con los datos del TPV fijados (la demo) ──────────────────────────────

    public function test_por_defecto_los_datos_del_tpv_se_pueden_cambiar(): void
    {
        $this->assertFalse(Admin_Settings::settings_locked(), 'una instalación normal no bloquea nada');
    }

    public function test_con_el_filtro_puesto_los_datos_del_tpv_quedan_fijados(): void
    {
        add_filter('convoca_gateway_settings_locked', '__return_true');

        $this->assertTrue(Admin_Settings::settings_locked());
        $this->assertSame(
            ['merchant_code', 'terminal', 'secret_key', 'bizum_merchant_code', 'environment'],
            Admin_Settings::locked_fields()
        );
    }

    public function test_bloqueado_no_se_pisa_el_comercio_ni_el_entorno(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'merchant_code' => '999008881',
            'terminal'      => '100',
            'environment'   => 'test',
            'secret_key'    => 'enc:loquesea',
        ];
        add_filter('convoca_gateway_settings_locked', '__return_true');

        $salida = $this->ajustes()->sanitize([
            'merchant_code' => '161197496',
            'terminal'      => '001',
            'environment'   => 'production',
            'secret_key'    => 'clave-nueva-que-no-debe-entrar',
        ]);

        $this->assertSame('999008881', $salida['merchant_code'], 'el comercio no se toca');
        $this->assertSame('100', $salida['terminal'], 'el terminal no se toca');
        $this->assertSame('test', $salida['environment'], 'la demo no salta a producción');
        $this->assertSame('enc:loquesea', $salida['secret_key'], 'la clave se queda como estaba');
    }

    // ── guardar una pestaña no borra las demás (gateway#60) ──────────────────────────────

    public function test_guardar_correos_conserva_el_tpv_y_la_pasarela(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'merchant_code' => '999008881',
            'terminal'      => '100',
            'environment'   => 'production',
            'iban'          => 'ES9121000418450200051332',
            'beneficiary'   => 'Asociación',
            'ok_page_id'    => 21,
            'ko_page_id'    => 22,
            'secret_key'    => 'enc:clave-de-produccion',
        ];

        $salida = $this->ajustes()->sanitize([
            '_tab'                  => 'emails',
            'email_success_subject' => 'Nuevo asunto',
        ]);

        $this->assertSame('999008881', $salida['merchant_code'], 'el FUC se conserva');
        $this->assertSame('100', $salida['terminal']);
        $this->assertSame('production', $salida['environment'], 'no vuelve a test');
        $this->assertSame('ES9121000418450200051332', $salida['iban'], 'el IBAN se conserva');
        $this->assertSame('Asociación', $salida['beneficiary']);
        $this->assertSame(21, $salida['ok_page_id']);
        $this->assertSame(22, $salida['ko_page_id']);
        $this->assertSame('enc:clave-de-produccion', $salida['secret_key']);
        $this->assertSame('Nuevo asunto', $salida['email_success_subject'], 'lo que se guarda sí cambia');
    }

    public function test_guardar_general_conserva_las_plantillas_de_correo(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = [
            'email_success_subject' => 'Asunto propio',
            'email_success_body'    => '<p>Cuerpo propio</p>',
            'email_confirmation'    => '0',
        ];

        $salida = $this->ajustes()->sanitize([
            '_tab'          => 'general',
            'merchant_code' => '123456789',
        ]);

        $this->assertSame('Asunto propio', $salida['email_success_subject']);
        $this->assertSame('<p>Cuerpo propio</p>', $salida['email_success_body']);
        $this->assertSame('0', $salida['email_confirmation'], 'el checkbox no se enciende solo');
    }

    // ── la clave cifrada no se cifra dos veces (gateway#61) ─────────────────────────────

    public function test_una_clave_ya_cifrada_no_se_cifra_dos_veces(): void
    {
        $salida = $this->ajustes()->sanitize([
            'secret_key' => 'enc:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo=',
        ]);

        $this->assertSame('enc:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo=', $salida['secret_key']);
    }

    public function test_una_clave_nueva_se_cifra(): void
    {
        $salida = $this->ajustes()->sanitize([
            'secret_key' => 'clave-de-pruebas-123456',
        ]);

        $this->assertStringStartsWith('enc:', (string) $salida['secret_key']);
        $this->assertNotSame('clave-de-pruebas-123456', $salida['secret_key']);
    }

    // ── un valor inválido no sustituye al bueno y la pantalla lo dice (#106) ────────────

    public function test_un_fuc_invalido_no_sustituye_al_guardado(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['merchant_code' => '999008881', 'terminal' => '001'];

        $salida = $this->ajustes()->sanitize(['_tab' => 'general', 'merchant_code' => '12345']);

        $this->assertContains('convoca_gateway_validation', $this->errores());
        $this->assertSame('999008881', $salida['merchant_code'], 'el FUC malo no puede sustituir al bueno');
    }

    public function test_un_terminal_invalido_no_sustituye_al_guardado(): void
    {
        $GLOBALS['__gw_options']['convoca_gateway_settings'] = ['merchant_code' => '999008881', 'terminal' => '001'];

        $salida = $this->ajustes()->sanitize(['_tab' => 'general', 'terminal' => 'abc']);

        $this->assertContains('convoca_gateway_validation', $this->errores());
        $this->assertSame('001', $salida['terminal']);
    }

    public function test_la_pantalla_de_ajustes_pinta_los_errores_de_validacion(): void
    {
        if (!defined('CONVOCA_IMAGES_URL')) {
            define('CONVOCA_IMAGES_URL', 'https://example.test/wp-content/plugins/convoca-core/assets/images/');
        }
        $GLOBALS['__gw_caps'] = ['manage_options' => true];
        $GLOBALS['__gw_transients']['settings_errors'] = [
            [
                'setting' => 'convoca_gateway_settings',
                'code'    => 'convoca_gateway_validation',
                'message' => 'El código de comercio debe tener exactamente 9 dígitos.',
                'type'    => 'error',
            ],
        ];
        $_GET = ['page' => 'conv-gateway-settings', 'tab' => 'general'];

        ob_start();
        $this->ajustes()->render_page();
        $html = (string) ob_get_clean();
        unset($GLOBALS['__gw_transients']['settings_errors']);

        $this->assertStringContainsString('El código de comercio debe tener exactamente 9 dígitos.', $html, 'sin settings_errors() el error se pierde');
        $this->assertStringContainsString('notice-error', $html);
    }
}
