<?php
/**
 * Variables de plantilla %fecha y %fecha_iso.
 *
 * Niche Creator sustituye sus variables al generar la ficha (`reemplazar()`, mapa cerrado sin filtros) y no
 * conoce la columna `fecha` de `niche_tabla` (fecha de importación de la fila, aproximada: ver el doc de datos
 * del sitio). Aquí se sustituyen al servir la página, de modo que valen también para fichas ya generadas.
 *
 *   %fecha      mes y año en el idioma del sitio, p. ej. «julio de 2025»
 *   %fecha_iso  AAAA-MM-DD, p. ej. «2025-07-15»
 *
 * Solo actúa sobre páginas con el meta `nichecreator_identificador` (id de la fila de `niche_tabla`). Si la fila
 * no tiene fecha, el marcador se elimina para que no se vea en pantalla.
 */

defined( 'ABSPATH' ) || exit;

class Niche_Creator_Plus_Fecha_Datos {

	public static function iniciar() {
		add_filter( 'the_content', array( __CLASS__, 'sustituir' ), 20 );
	}

	public static function sustituir( $contenido ) {
		if ( ! is_string( $contenido ) || strpos( $contenido, '%fecha' ) === false ) {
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
		$fecha = $wpdb->get_var( $wpdb->prepare( "SELECT fecha FROM {$wpdb->prefix}niche_tabla WHERE id = %d", $fila ) );
		$ts    = $fecha ? strtotime( $fecha . ' 12:00:00 UTC' ) : false;
		$iso   = $ts ? gmdate( 'Y-m-d', $ts ) : '';
		$mes   = $ts ? date_i18n( 'F \d\e Y', $ts, true ) : '';
		// %fecha_iso antes que %fecha: el segundo es prefijo del primero.
		return str_replace( array( '%fecha_iso', '%fecha' ), array( $iso, $mes ), $contenido );
	}
}
