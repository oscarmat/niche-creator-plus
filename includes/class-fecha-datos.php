<?php
/**
 * Variables de plantilla %fecha y %hoy.
 *
 * Niche Creator sustituye sus variables al generar la ficha (`reemplazar()`, mapa cerrado sin filtros). Estas dos
 * se sustituyen al servir la página, de modo que valen también para fichas ya generadas:
 *
 *   %fecha  fecha de los datos de la fila (columna `fecha` de `niche_tabla`; aproximada hasta que se refresquen
 *           los datos), como mes y año en el idioma del sitio, p. ej. «julio de 2025»
 *   %hoy    horario de hoy según el día de la semana (hora de Madrid / zona del sitio) y las columnas lunes…domingo,
 *           p. ej. «Hoy: 10:00–22:00». Vacío si la fila no tiene horario.
 *
 * No se llama `%horario_hoy` porque Niche Creator ya sustituye `%horario` y lo dejaría a medias.
 * Solo actúa sobre páginas con el meta `nichecreator_identificador` (id de la fila de `niche_tabla`).
 * Si el dato no existe, el marcador se elimina para que no se vea en pantalla.
 * Aviso: con caché de página, %hoy queda fijo hasta que se purgue.
 */

defined( 'ABSPATH' ) || exit;

class Niche_Creator_Plus_Fecha_Datos {

	/** Columna de `niche_tabla` de cada día, indexada por wp_date('w') (0 = domingo). */
	const DIAS = array( 'domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado' );

	public static function iniciar() {
		add_filter( 'the_content', array( __CLASS__, 'sustituir' ), 20 );
	}

	public static function sustituir( $contenido ) {
		if ( ! is_string( $contenido ) || ( strpos( $contenido, '%fecha' ) === false && strpos( $contenido, '%hoy' ) === false ) ) {
			return $contenido;
		}
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return $contenido;
		}
		$fila = (int) get_post_meta( $post_id, 'nichecreator_identificador', true );
		if ( $fila <= 0 ) {
			return $contenido;
		}
		global $wpdb;
		$dia = self::DIAS[ (int) wp_date( 'w' ) ];
		$r   = $wpdb->get_row( $wpdb->prepare( "SELECT fecha, `$dia` AS hoy FROM {$wpdb->prefix}niche_tabla WHERE id = %d", $fila ) );

		$ts    = ( $r && $r->fecha ) ? strtotime( $r->fecha . ' 12:00:00 UTC' ) : false;
		$fecha = $ts ? date_i18n( 'F \d\e Y', $ts, true ) : '';
		// Las filas guardan «lunes: 10:00–22:00»: se quita el nombre del día.
		$horas = ( $r && $r->hoy ) ? trim( preg_replace( '/^[^:]+:\s*/u', '', $r->hoy ) ) : '';
		$hoy   = $horas !== '' ? 'Hoy: ' . esc_html( $horas ) : '';

		return str_replace( array( '%fecha', '%hoy' ), array( $fecha, $hoy ), $contenido );
	}
}
