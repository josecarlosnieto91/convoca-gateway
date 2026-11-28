<?php
/**
 * Los ajustes de recurrencia sin consumidor se retiran (#26).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class RecurringSettingsRetiredTest extends TestCase {

		public function test_la_limpieza_quita_solo_las_claves_de_recurrencia(): void {
			$entrada = array(
				'email_confirmation'     => '1',
				'recurring_enabled'      => '1',
				'recurring_period'       => 'monthly',
				'recurring_max_charges'  => 12,
				'recurring_grace_period' => 7,
			);
			$salida = \Convoca\Gateway\Admin_Settings::strip_recurring_settings( $entrada );
			$this->assertSame( array( 'email_confirmation' => '1' ), $salida );
		}

		public function test_la_pantalla_ya_no_pinta_ni_guarda_recurrencia(): void {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Admin_Settings.php' );
			$this->assertStringNotContainsString( 'Habilitar pagos recurrentes', $src );
			$this->assertStringNotContainsString( "'recurring_enabled'        =>", $src );
			$this->assertStringContainsString( 'strip_recurring_settings', $src );
		}
	}
}
