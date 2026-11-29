<?php
/**
 * Regenerar fichas sueltas de Niche Creator.
 *
 * POST /wp-json/ncplus/v1/regenerar-fichas {"ids": [2052, 2060], "aplicar": false}
 *
 * Niche Creator solo genera fichas por tramos (`crear_duplicados` con inicio/offset sobre `niche_tabla`).
 * Aquí se encola una acción propia por ficha que lanza ese mismo proceso con offset 1 sobre su fila, pero con
 * la configuración forzada a `publish` y sin programación, y un filtro que restaura el estado y la fecha que la
 * ficha tenía: con la configuración guardada (`future` + minutos entre fichas) `actualizar_post_existente`
 * reprogramaría la ficha para dentro de días o publicaría antes de tiempo una programada. Regenera fichas
 * publicadas o programadas (`future`); no toca su estado ni su fecha.
 * Por defecto simula; con `aplicar` true encola.
 *
 * POST /wp-json/ncplus/v1/crear-categorias {"pares": [["Vizcaya", "Orozco"]], "aplicar": false}
 * Crea solo categorías hija que aún no existen (no regenera las existentes), con la configuración de categorías guardada.
 */

defined( 'ABSPATH' ) || exit;

class Niche_Creator_Plus_Regenerar_Fichas {

	const HOOK  = 'ncplus_regenerar_ficha';
	const HOOK_CAT = 'ncplus_crear_categoria';
	const GRUPO = 'niche_creator_plus';
	const MAX   = 50;

	public static function iniciar() {
		add_action( 'rest_api_init', array( __CLASS__, 'rutas' ) );
		add_action( self::HOOK, array( __CLASS__, 'ejecutar' ), 10, 1 );
		add_action( self::HOOK_CAT, array( __CLASS__, 'ejecutar_categoria' ), 10, 2 );
	}

	public static function rutas() {
		register_rest_route( 'ncplus/v1', '/regenerar-fichas', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'ids'     => array( 'required' => true, 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
				'aplicar' => array( 'type' => 'boolean', 'default' => false ),
			),
		) );
		register_rest_route( 'ncplus/v1', '/crear-categorias', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_categorias' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'pares'   => array( 'required' => true, 'type' => 'array' ),
				'aplicar' => array( 'type' => 'boolean', 'default' => false ),
			),
		) );
	}

	/**
	 * Comprueba un par categoriapadre/SearchRequest sin tocar nada: debe existir en niche_tabla (escrapeo de la
	 * configuración de categorías) y su categoría hija NO debe existir todavía (solo se crean las que faltan).
	 * La posición se verifica con la misma consulta DISTINCT ... LIMIT 1 OFFSET n que usa `fun_cargar_categorias`.
	 */
	public static function comprobar_categoria( $padre, $hija ) {
		global $wpdb;
		foreach ( array( 'fun_cargar_categorias', 'nichecreator_cargar_cache', 'normalizar', 'cache_key' ) as $f ) {
			if ( ! function_exists( $f ) ) {
				return array( 'ok' => false, 'motivo' => "Niche Creator no está activo ($f no existe)" );
			}
		}
		$escrapeo = wp_unslash( (string) get_option( 'nichecreator_selectescrapeo', '' ) );
		if ( $escrapeo === '' ) {
			return array( 'ok' => false, 'motivo' => 'sin escrapeo seleccionado en la configuración de categorías' );
		}
		$tabla = $wpdb->prefix . 'niche_tabla';
		$pares = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT SearchRequest, categoriapadre FROM $tabla WHERE escrapeo = %s", $escrapeo ) );
		$idx   = null;
		foreach ( $pares as $i => $par ) {
			if ( $par->categoriapadre === $padre && $par->SearchRequest === $hija ) {
				$idx = $i;
				break;
			}
		}
		if ( $idx === null ) {
			return array( 'ok' => false, 'motivo' => "el par '$padre|$hija' no está en niche_tabla (escrapeo '$escrapeo')" );
		}
		$en_pos = $wpdb->get_row( $wpdb->prepare( "SELECT DISTINCT SearchRequest, categoriapadre FROM $tabla WHERE escrapeo = %s LIMIT 1 OFFSET %d", $escrapeo, $idx ) );
		if ( ! $en_pos || $en_pos->categoriapadre !== $padre || $en_pos->SearchRequest !== $hija ) {
			return array( 'ok' => false, 'motivo' => 'la posición del par no se confirma con LIMIT/OFFSET: no se crea' );
		}
		$cats  = nichecreator_cargar_cache();
		$clave = cache_key( normalizar( $padre ), normalizar( $hija ) );
		if ( ! empty( $cats[ $clave ]['hija_id'] ) ) {
			return array( 'ok' => false, 'motivo' => "la categoría ya existe (página {$cats[ $clave ]['hija_id']}): no se regenera" );
		}
		return array( 'ok' => true, 'escrapeo' => $escrapeo, 'inicio' => $idx + 1, 'total' => count( $pares ),
			'padre_existe' => ! empty( $cats[ cache_key( normalizar( $padre ) ) ]['padre_id'] ) );
	}

	public static function rest_categorias( WP_REST_Request $req ) {
		$pares = (array) $req->get_param( 'pares' );
		if ( ! $pares || count( $pares ) > self::MAX ) {
			return new WP_Error( 'ncplus_pares', 'Indica entre 1 y ' . self::MAX . ' pares [padre, hija].', array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'ncplus_as', 'Action Scheduler no está disponible.', array( 'status' => 500 ) );
		}
		$aplicar = (bool) $req->get_param( 'aplicar' );
		$salida  = array();
		foreach ( $pares as $par ) {
			$padre = (string) ( $par[0] ?? '' );
			$hija  = (string) ( $par[1] ?? '' );
			$r     = array( 'padre' => $padre, 'hija' => $hija ) + self::comprobar_categoria( $padre, $hija );
			if ( $r['ok'] && $aplicar ) {
				$accion      = as_enqueue_async_action( self::HOOK_CAT, array( $padre, $hija ), self::GRUPO, true );
				$r['accion'] = $accion ? (int) $accion : null;
				if ( ! $accion ) {
					$r['ok']     = false;
					$r['motivo'] = 'no se pudo encolar (¿ya hay una pendiente para ese par?)';
				}
			}
			$salida[] = $r;
		}
		return rest_ensure_response( array( 'modo' => $aplicar ? 'aplicar' : 'simulacion', 'categorias' => $salida ) );
	}

	/** Acción de Action Scheduler: crea una categoría hija con la configuración de categorías guardada. */
	public static function ejecutar_categoria( $padre, $hija ) {
		$r = self::comprobar_categoria( (string) $padre, (string) $hija );
		if ( empty( $r['ok'] ) ) {
			error_log( "Niche Creator Plus: crear categoría $padre|$hija cancelado: " . ( $r['motivo'] ?? '?' ) );
			return;
		}
		fun_cargar_categorias( $r['total'], $r['inicio'], 1, $r['escrapeo'] );
		error_log( "Niche Creator Plus: categoría $padre|$hija procesada (posición {$r['inicio']} de {$r['total']})" );
	}

	/**
	 * Comprueba una ficha sin tocar nada. Devuelve ['ok' => bool, ...datos o 'motivo'].
	 * La posición se verifica con la misma consulta (LIMIT 1 OFFSET n) que usará `fun_crear_duplicados`.
	 */
	public static function comprobar( $id ) {
		global $wpdb;
		foreach ( array( 'fun_crear_duplicados', 'nichecreator_cargar_cachefichas' ) as $f ) {
			if ( ! function_exists( $f ) ) {
				return array( 'ok' => false, 'motivo' => "Niche Creator no está activo ($f no existe)" );
			}
		}
		$id        = (int) $id;
		$escrapeo  = wp_unslash( (string) get_option( 'nichecreator_dupliescrapeo', '' ) );
		$datos     = get_option( 'nichecreator_datosduplicados' );
		$plantilla = is_array( $datos ) ? (int) ( $datos['plantillas'] ?? 0 ) : 0;
		if ( $escrapeo === '' || ! $plantilla ) {
			return array( 'ok' => false, 'motivo' => 'sin escrapeo o plantilla en la configuración de fichas' );
		}
		$tabla = $wpdb->prefix . 'niche_tabla';
		$fila  = $wpdb->get_row( $wpdb->prepare( "SELECT id, escrapeo, categoriapadre, SearchRequest FROM $tabla WHERE id = %d", $id ) );
		if ( ! $fila ) {
			return array( 'ok' => false, 'motivo' => 'no existe esa fila en niche_tabla' );
		}
		if ( $fila->escrapeo !== $escrapeo ) {
			return array( 'ok' => false, 'motivo' => "la fila está en escrapeo '{$fila->escrapeo}', no en '$escrapeo'" );
		}
		$antes    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $tabla WHERE escrapeo = %s AND id < %d", $escrapeo, $id ) );
		$total    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $tabla WHERE escrapeo = %s", $escrapeo ) );
		$inicio   = $antes + 1;
		$en_pos   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $tabla WHERE escrapeo = %s LIMIT 1 OFFSET %d", $escrapeo, $antes ) );
		if ( $en_pos !== $id ) {
			return array( 'ok' => false, 'motivo' => "la posición $inicio no corresponde a la fila (MySQL devuelve $en_pos): no se regenera" );
		}
		// Sin la categoría hija, `actualizar_post_existente` recibe hijaid=0 y deja la ficha sin padre.
		if ( (string) $fila->SearchRequest !== '' ) {
			if ( ! function_exists( 'nichecreator_cargar_cache' ) || ! function_exists( 'normalizar' ) ) {
				return array( 'ok' => false, 'motivo' => 'Niche Creator no está activo (falta la caché de categorías)' );
			}
			$cats = nichecreator_cargar_cache();
			$clave = normalizar( $fila->categoriapadre ) . '|' . normalizar( $fila->SearchRequest );
			if ( empty( $cats[ $clave ]['hija_id'] ) ) {
				return array( 'ok' => false, 'motivo' => "la categoría '$clave' no existe: genérala antes de regenerar la ficha" );
			}
		}
		$cache   = nichecreator_cargar_cachefichas();
		$post_id = (int) ( $cache[ $id ] ?? 0 );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return array( 'ok' => false, 'motivo' => 'la ficha no existe todavía (crearla es otra operación)' );
		}
		$estado = get_post_status( $post_id );
		if ( ! in_array( $estado, array( 'publish', 'future' ), true ) ) {
			return array( 'ok' => false, 'motivo' => "la ficha $post_id está en estado '$estado', solo se regeneran las publicadas o programadas" );
		}
		return array(
			'ok' => true, 'post_id' => $post_id, 'estado' => $estado, 'slug_actual' => get_post_field( 'post_name', $post_id ),
			'plantilla' => $plantilla, 'escrapeo' => $escrapeo, 'inicio' => $inicio, 'total' => $total,
		);
	}

	public static function rest( WP_REST_Request $req ) {
		$ids = array_values( array_unique( array_map( 'intval', (array) $req->get_param( 'ids' ) ) ) );
		if ( ! $ids || count( $ids ) > self::MAX ) {
			return new WP_Error( 'ncplus_ids', 'Indica entre 1 y ' . self::MAX . ' ids.', array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'ncplus_as', 'Action Scheduler no está disponible.', array( 'status' => 500 ) );
		}
		$aplicar = (bool) $req->get_param( 'aplicar' );
		$salida  = array();
		foreach ( $ids as $id ) {
			$r = self::comprobar( $id );
			$r = array( 'id' => $id ) + $r;
			if ( $r['ok'] && $aplicar ) {
				$accion      = as_enqueue_async_action( self::HOOK, array( $id ), self::GRUPO, true );
				$r['accion'] = $accion ? (int) $accion : null;
				if ( ! $accion ) {
					$r['ok']     = false;
					$r['motivo'] = 'no se pudo encolar (¿ya hay una pendiente para esa ficha?)';
				}
			}
			$salida[] = $r;
		}
		return rest_ensure_response( array( 'modo' => $aplicar ? 'aplicar' : 'simulacion', 'fichas' => $salida ) );
	}

	/** Acción de Action Scheduler: regenera una ficha con la configuración forzada. */
	public static function ejecutar( $id ) {
		$id = (int) $id;
		$r  = self::comprobar( $id );
		if ( empty( $r['ok'] ) ) {
			error_log( "Niche Creator Plus: regenerar ficha $id cancelado: " . ( $r['motivo'] ?? '?' ) );
			return;
		}
		$forzar = function ( $valor ) {
			if ( is_array( $valor ) ) {
				$valor['type']         = 'publish';
				$valor['programacion'] = 0;
			}
			return $valor;
		};
		$original  = get_post( $r['post_id'] );
		$conservar = function ( $data, $postarr ) use ( $original ) {
			if ( (int) ( $postarr['ID'] ?? 0 ) === (int) $original->ID ) {
				$data['post_status']   = $original->post_status;
				$data['post_date']     = $original->post_date;
				$data['post_date_gmt'] = $original->post_date_gmt;
			}
			return $data;
		};
		add_filter( 'option_nichecreator_datosduplicados', $forzar );
		add_filter( 'wp_insert_post_data', $conservar, 99, 2 );
		try {
			fun_crear_duplicados( $r['plantilla'], $r['total'], $r['inicio'], 1, $r['escrapeo'] );
			error_log( "Niche Creator Plus: ficha $id (post {$r['post_id']}) regenerada; slug " . get_post_field( 'post_name', $r['post_id'] ) );
		} finally {
			remove_filter( 'option_nichecreator_datosduplicados', $forzar );
			remove_filter( 'wp_insert_post_data', $conservar, 99 );
		}
	}
}
