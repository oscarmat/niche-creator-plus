<?php
/**
 * Variables y bloques condicionales de plantilla de ficha, resueltos al servir la página.
 *
 * Niche Creator sustituye sus variables al generar la ficha (`reemplazar()`, mapa cerrado sin filtros). Aquí se
 * resuelve lo que él no sabe hacer, de modo que vale también para fichas ya generadas:
 *
 * Variables
 *   %fecha  fecha de los datos de la fila (columna `fecha` de `niche_tabla`; aproximada hasta que se refresquen
 *           los datos), como mes y año en el idioma del sitio, p. ej. «julio de 2025»
 *   %hoy    horario de hoy según el día de la semana (zona del sitio) y las columnas lunes…domingo,
 *           p. ej. «Hoy: 10:00–22:00». Vacío si la fila no tiene horario.
 *   (No se llama `%horario_hoy`: Niche Creator ya sustituye `%horario` y lo dejaría a medias.)
 *
 * Bloque condicional  {{texto|%dato|texto|%dato|texto}}
 *   Niche Creator sustituye los %dato al generar (dentro del bloque también) y deja las llaves y las barras. Al
 *   servir la página, los tramos pares son texto fijo y los impares son datos: si algún dato está vacío (o es 0),
 *   se omite todo el bloque; si no, se muestra el texto con los datos y sin llaves ni barras.
 *     {{ · Operadores: |%var2|}}                       -> « · Operadores: Ria»  o nada
 *     {{Clasificación: |%valoracion|/5 (|%reviews|)}}  -> «Clasificación: 4.9/5 (2003)»  o nada
 *   Si el bloque era lo único dentro de un <p> o <li>, también se quita ese elemento vacío.
 *   Un dato que contenga «|» o «}}» no se admite (no hay ninguno en niche_tabla en los campos usados).
 *
 * Solo actúa sobre páginas con el meta `nichecreator_identificador` (id de la fila de `niche_tabla`).
 * Aviso: con caché de página, %hoy queda fijo hasta que se purgue.
 */

defined( 'ABSPATH' ) || exit;

class Niche_Creator_Plus_Fecha_Datos {

	/** Columna de `niche_tabla` de cada día, indexada por wp_date('w') (0 = domingo). */
	const DIAS = array( 'domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado' );

	/** Marca interna de «bloque omitido» (no puede aparecer en el contenido). */
	const OMITIDO = "\x01";

	public static function iniciar() {
		add_filter( 'the_content', array( __CLASS__, 'sustituir' ), 20 );
	}

	public static function sustituir( $contenido ) {
		if ( ! is_string( $contenido ) ) {
			return $contenido;
		}
		$vars = strpos( $contenido, '%fecha' ) !== false || strpos( $contenido, '%hoy' ) !== false;
		$cond = strpos( $contenido, '{{' ) !== false;
		if ( ! $vars && ! $cond ) {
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
		if ( $vars ) {
			$contenido = self::variables( $contenido, $fila );
		}
		if ( $cond ) {
			$contenido = self::condicionales( $contenido );
		}
		return $contenido;
	}

	private static function variables( $contenido, $fila ) {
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

	/** Resuelve los bloques {{texto|dato|texto}}: omite el bloque entero si algún dato está vacío. */
	public static function condicionales( $contenido ) {
		$omitido = false;
		$salida  = preg_replace_callback( '/\{\{([^{}]*)\}\}/', function ( $m ) use ( &$omitido ) {
			$texto = '';
			foreach ( explode( '|', $m[1] ) as $i => $parte ) {
				if ( $i % 2 === 1 && self::vacio( $parte ) ) {
					$omitido = true;
					return self::OMITIDO;
				}
				$texto .= $parte;
			}
			return $texto;
		}, $contenido );
		if ( $omitido ) {
			// Un <p> o <li> que solo contenía un bloque omitido se quita entero.
			$salida = preg_replace( '#<(p|li)\b[^>]*>\s*' . self::OMITIDO . '\s*</\1>#u', '', $salida );
		}
		return str_replace( self::OMITIDO, '', $salida );
	}

	/** Vacío: sin texto, o un cero (nota 0, 0 reseñas). */
	private static function vacio( $dato ) {
		$dato = trim( wp_strip_all_tags( $dato ) );
		return $dato === '' || preg_match( '/^0+([.,]0+)?$/', $dato ) === 1;
	}
}
