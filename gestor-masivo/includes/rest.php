<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

class Rest {
	const NS = 'gestor-masivo/v1';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	private static function route( $path, $method, $callback, $admin = false ) {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $method,
				'permission_callback' => function ( $request ) use ( $admin ) {
					if ( $admin ) {
						return current_user_can( 'manage_options' );
					}
					$type = $request->get_param( 'type' );
					return is_string( $type ) ? Access::can_open( $type ) : (bool) self::panels();
				},
				'callback'            => function ( $request ) use ( $callback ) {
					try {
						return rest_ensure_response( self::$callback( $request ) );
					} catch ( \Throwable $e ) {
						$known = $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException;
						if ( ! $known ) {
							error_log( 'Gestor Masivo: ' . $e ); // phpcs:ignore
						}
						return new \WP_Error( 'gmas_error', $known ? $e->getMessage() : 'Error interno; revise el registro de errores.', array( 'status' => $known ? 400 : 500 ) );
					}
				},
			)
		);
	}

	public static function routes() {
		self::route( '/schema', 'GET', 'schema' );
		self::route( '/rows', 'POST', 'rows' );
		self::route( '/save', 'POST', 'save' );
		self::route( '/tasks', 'GET', 'tasks' );
		self::route( '/tasks', 'POST', 'create_task' );
		self::route( '/tasks/(?P<id>\d+)/(?P<action>run|undo|cancel|details)', 'POST', 'task_action' );
		self::route( '/presets', 'POST', 'save_preset' );
		self::route( '/presets/(?P<id>\d+)', 'DELETE', 'delete_preset' );
		self::route( '/stock/(?P<id>\d+)', 'GET', 'stock' );
		self::route( '/settings', 'GET', 'settings', true );
		self::route( '/settings', 'POST', 'save_settings', true );
		self::route( '/exports', 'POST', 'save_export' );
		self::route( '/exports/(?P<id>[a-z0-9]+)', 'DELETE', 'delete_export' );
	}

	public static function panels() {
		$out = array();
		foreach ( Schema::types() as $key => $type ) {
			if ( Access::can_open( $key ) ) {
				$out[ $key ] = $type['label'];
			}
		}
		return $out;
	}

	/** Todas las rutas con datos exigen un tipo; permission_callback ya comprobó el acceso a él. */
	private static function type( $request ) {
		$type = $request->get_param( 'type' );
		if ( ! is_string( $type ) || ! Access::can_open( $type ) ) {
			throw new \RuntimeException( 'No tiene acceso a este panel.' );
		}
		return $type;
	}

	private static function query( $request ) {
		$out = array();
		foreach ( array( 'filter', 'search', 'sort', 'dir', 'variations' ) as $key ) {
			$out[ $key ] = $request->get_param( $key );
		}
		return $out;
	}

	private static function schema( $request ) {
		global $wpdb;
		$type    = self::type( $request );
		$engine  = new Engine( $type );
		$presets = array();
		// phpcs:ignore WordPress.DB
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Tasks::table( 'presets' ) . ' WHERE type=%s AND (user_id=%d OR shared=1) ORDER BY name', $type, get_current_user_id() ) ) as $row ) {
			$presets[] = array( 'id' => (int) $row->id, 'kind' => $row->kind, 'name' => $row->name, 'shared' => (bool) $row->shared, 'mine' => (int) $row->user_id === get_current_user_id(), 'data' => json_decode( $row->data, true ) );
		}
		$exports = array();
		foreach ( Output::exports() as $export ) {
			if ( $export['type'] === $type && ( current_user_can( 'manage_options' ) || get_current_user_id() === $export['user_id'] ) ) {
				$exports[] = array_intersect_key( $export, array_flip( array( 'id', 'name', 'every', 'time', 'email', 'last' ) ) );
			}
		}
		$operations = array();
		foreach ( array( 'text', 'longtext', 'number', 'select', 'bool', 'multi', 'date', 'datetime', 'image' ) as $kind ) {
			$operations[ $kind ] = Engine::operations( $kind );
		}
		return array(
			'type'       => $type,
			'columns'    => Schema::for_client( $type ),
			'presets'    => $presets,
			'exports'    => $exports,
			'operations' => $operations,
			'can'        => array( 'create' => $engine->supports( 'create' ), 'duplicate' => $engine->supports( 'duplicate' ), 'trash' => $engine->supports( 'trash' ) ),
		);
	}

	private static function rows( $request ) {
		$type  = self::type( $request );
		$query = new Query( $type, self::query( $request ) );
		$per   = min( 200, max( 1, (int) ( $request['per_page'] ?? 100 ) ) );
		$page  = max( 1, (int) ( $request['page'] ?? 1 ) );
		$cols  = $request['cols'];
		$out   = array( 'rows' => ( new Engine( $type ) )->rows( $query->ids( $per, ( $page - 1 ) * $per ), is_array( $cols ) ? $cols : null ) );
		if ( 1 === $page ) {
			$out['total'] = $query->count();
		}
		return $out;
	}

	/** Guarda ediciones en línea e importaciones. Una misma tarea agrupa varios envíos. */
	private static function save( $request ) {
		$type   = self::type( $request );
		$rows   = (array) $request['rows'];
		$import = 'import' === $request['kind'];
		if ( ! $rows || count( $rows ) > 100 ) {
			throw new \InvalidArgumentException( 'Envíe entre 1 y 100 registros.' );
		}
		$engine = new Engine( $type );
		if ( $request['task_id'] ) {
			$task = self::own_task( (int) $request['task_id'] );
			if ( $task->type !== $type || ! in_array( $task->kind, array( 'inline', 'import' ), true ) ) {
				throw new \InvalidArgumentException( 'Tarea no válida.' );
			}
		} else {
			$title = sanitize_text_field( (string) $request['title'] );
			$task  = Tasks::create( $import ? 'import' : 'inline', $type, '' !== $title ? $title : ( $import ? 'Importación CSV' : 'Edición en línea' ) );
		}
		$errors  = array();
		$saved   = array();
		$created = 0;
		foreach ( $rows as $index => $row ) {
			$id     = (int) ( $row['id'] ?? 0 );
			$ref    = $row['ref'] ?? $id;
			$values = (array) ( $row['values'] ?? array() );
			try {
				if ( ! $id && $import && isset( $values['sku'] ) ) {
					$id = $engine->find_by_sku( $values['sku'] );
				}
				if ( $id ) {
					if ( $import ) {
						foreach ( Schema::columns( $type ) as $key => $col ) {
							if ( ! $col['edit'] ) {
								unset( $values[ $key ] );
							}
						}
					}
					Tasks::log( $task->id, $id, $engine->update( $id, $values ) );
				} else {
					if ( $import && 'product' === $type && ! empty( $request['auto_sku'] ) && '' === trim( (string) ( $values['sku'] ?? '' ) ) ) {
						$values['sku'] = self::auto_sku( (string) ( $values['name'] ?? '' ) );
					}
					$id = $engine->create( $values );
					Tasks::log( $task->id, $id, array( array( '__create', null, null ) ) );
					++$created;
				}
				$saved[ $ref ] = $id;
			} catch ( \Throwable $e ) {
				$errors[] = array( $ref, $e->getMessage() );
			}
		}
		Tasks::finish( $task->id, count( $rows ), count( $errors ), array_slice( array_merge( $task->errors, $errors ), 0, 200 ) );
		$cols = $request['cols'];
		return array(
			'task_id' => (int) $task->id,
			'errors'  => $errors,
			'saved'   => (object) $saved,
			'created' => $created,
			'rows'    => $import ? array() : $engine->rows( array_values( $saved ), is_array( $cols ) ? $cols : null ),
		);
	}

	private static function auto_sku( $name ) {
		$base = strtoupper( substr( str_replace( '-', '', sanitize_title( remove_accents( $name ) ) ), 0, 6 ) );
		do {
			$sku = ( $base ? $base : 'SKU' ) . '-' . strtoupper( wp_generate_password( 6, false ) );
		} while ( wc_get_product_id_by_sku( $sku ) );
		return $sku;
	}

	private static function own_task( $id ) {
		$task = Tasks::get( $id );
		if ( ! $task || ! Access::can_open( $task->type ) || ( (int) $task->user_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) ) {
			throw new \RuntimeException( 'Tarea no encontrada.' );
		}
		return $task;
	}

	private static function tasks( $request ) {
		global $wpdb;
		$table = Tasks::table( 'tasks' );
		$where = current_user_can( 'manage_options' ) ? '1=1' : $wpdb->prepare( 'user_id=%d', get_current_user_id() );
		$out   = array();
		foreach ( $wpdb->get_col( "SELECT id FROM $table WHERE $where ORDER BY id DESC LIMIT 100" ) as $id ) { // phpcs:ignore WordPress.DB
			$out[] = Tasks::view( Tasks::get( $id ) );
		}
		return $out;
	}

	private static function create_task( $request ) {
		$type = self::type( $request );
		$kind = (string) $request['kind'];
		if ( ! in_array( $kind, array( 'bulk', 'trash', 'delete', 'duplicate' ), true ) ) {
			throw new \InvalidArgumentException( 'Acción desconocida.' );
		}
		$engine = new Engine( $type );
		if ( 'bulk' !== $kind && ! ( 'delete' === $kind || $engine->supports( $kind ) ) ) {
			throw new \InvalidArgumentException( 'Este panel no admite esa acción.' );
		}
		$payload = array();
		if ( is_array( $request['ids'] ) ) {
			$payload['scope'] = array( 'ids' => wp_parse_id_list( $request['ids'] ) );
			$count            = count( $payload['scope']['ids'] );
		} elseif ( is_array( $request['query'] ) ) {
			$payload['scope'] = array( 'query' => $request['query'] );
			$count            = ( new Query( $type, $request['query'] ) )->count();
		} else {
			// Sin alcance explícito no se hace nada: nunca se asume "todos".
			throw new \InvalidArgumentException( 'Indique qué registros modificar.' );
		}
		if ( 'bulk' === $kind ) {
			$payload['actions'] = $engine->validate_actions( $request['actions'] );
		}
		$titles = array( 'bulk' => 'Edición masiva', 'trash' => 'Mover a la papelera', 'delete' => 'Eliminar definitivamente', 'duplicate' => 'Duplicar' );
		$title  = sanitize_text_field( (string) $request['title'] );
		$title  = '' !== $title ? $title : $titles[ $kind ];
		if ( $request['run_at'] ) {
			$when = date_create_immutable( str_replace( 'T', ' ', (string) $request['run_at'] ), wp_timezone() );
			if ( ! $when || $when->getTimestamp() <= time() ) {
				throw new \InvalidArgumentException( 'La fecha programada debe ser futura.' );
			}
			$task = Tasks::create( $kind, $type, $title, $payload, array( 'status' => 'scheduled', 'total' => $count, 'run_at' => gmdate( 'Y-m-d H:i:s', $when->getTimestamp() ) ) );
			Tasks::schedule( $task->id, $when->getTimestamp() );
			return Tasks::view( $task );
		}
		if ( ! $count ) {
			throw new \InvalidArgumentException( 'No hay registros que coincidan.' );
		}
		$task = Tasks::create( $kind, $type, $title, $payload );
		Tasks::fill_queue( $task );
		Tasks::schedule( $task->id, time() + 120 );
		return Tasks::view( Tasks::get( $task->id ) );
	}

	private static function task_action( $request ) {
		global $wpdb;
		$task = self::own_task( (int) $request['id'] );
		switch ( $request['action'] ) {
			case 'run':
				if ( 'running' !== $task->status ) {
					return Tasks::view( $task );
				}
				return Tasks::view( Tasks::run( $task->id ) );
			case 'undo':
				return Tasks::view( Tasks::undo( $task ) );
			case 'cancel':
				Tasks::cancel( $task );
				return Tasks::view( Tasks::get( $task->id ) );
		}
		$cols = Schema::columns( $task->type );
		$out  = array();
		// phpcs:ignore WordPress.DB
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Tasks::table( 'details' ) . ' WHERE task_id=%d ORDER BY id LIMIT 500', $task->id ) ) as $row ) {
			$out[] = array(
				'record' => (int) $row->record_id,
				'field'  => '__create' === $row->field ? 'Creado' : ( '__trash' === $row->field ? 'Enviado a la papelera' : ( $cols[ $row->field ]['label'] ?? $row->field ) ),
				'prev'   => self::text( $row->prev, $cols[ $row->field ] ?? null ),
				'next'   => self::text( $row->next, $cols[ $row->field ] ?? null ),
				'undone' => (bool) $row->undone,
			);
		}
		return $out;
	}

	private static function text( $json, $col ) {
		$value = json_decode( (string) $json, true );
		if ( is_bool( $value ) ) {
			return $value ? 'Sí' : 'No';
		}
		$names = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			$names[] = $col && null !== $col['options'] && isset( $col['options'][ $item ] ) ? html_entity_decode( (string) $col['options'][ $item ], ENT_QUOTES, 'UTF-8' ) : (string) $item;
		}
		return mb_strimwidth( implode( ', ', $names ), 0, 200, '…' );
	}

	private static function save_preset( $request ) {
		global $wpdb;
		$type = self::type( $request );
		$kind = (string) $request['kind'];
		$name = sanitize_text_field( (string) $request['name'] );
		if ( ! in_array( $kind, array( 'view', 'search', 'bulk' ), true ) || '' === $name || ! is_array( $request['data'] ) ) {
			throw new \InvalidArgumentException( 'Indique un nombre.' );
		}
		$wpdb->insert( Tasks::table( 'presets' ), array( 'kind' => $kind, 'type' => $type, 'name' => $name, 'data' => wp_json_encode( $request['data'] ), 'shared' => $request['shared'] ? 1 : 0, 'user_id' => get_current_user_id() ) );
		return array( 'id' => (int) $wpdb->insert_id, 'kind' => $kind, 'name' => $name, 'shared' => (bool) $request['shared'], 'mine' => true, 'data' => $request['data'] );
	}

	private static function delete_preset( $request ) {
		global $wpdb;
		$where = array( 'id' => (int) $request['id'] );
		if ( ! current_user_can( 'manage_options' ) ) {
			$where['user_id'] = get_current_user_id();
		}
		return array( 'deleted' => (bool) $wpdb->delete( Tasks::table( 'presets' ), $where ) );
	}

	private static function stock( $request ) {
		global $wpdb;
		if ( ! Access::can_open( 'product' ) ) {
			throw new \RuntimeException( 'Sin acceso.' );
		}
		$out = array();
		// phpcs:ignore WordPress.DB
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Tasks::table( 'stock_log' ) . ' WHERE product_id=%d ORDER BY id DESC LIMIT 200', $request['id'] ) ) as $row ) {
			$user  = get_userdata( $row->user_id );
			$out[] = array( get_date_from_gmt( $row->created_at, 'Y-m-d H:i' ), $row->prev ?? '—', $row->next ?? '—', $row->source, $user ? $user->display_name : '—' );
		}
		return $out;
	}

	private static function settings() {
		$roles = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( ! get_role( $slug )->has_cap( 'manage_options' ) ) {
				$roles[ $slug ] = translate_user_role( $name );
			}
		}
		$types = array();
		foreach ( Schema::types() as $key => $type ) {
			$types[ $key ] = $type['label'];
		}
		$rules = Access::rules();
		return array( 'roles' => $roles, 'types' => $types, 'access' => array( 'roles' => (object) $rules['roles'], 'emails' => (object) $rules['emails'] ), 'invoice' => Output::invoice_settings() );
	}

	private static function save_settings( $request ) {
		$types = array_keys( Schema::types() );
		$clean = array( 'roles' => array(), 'emails' => array() );
		foreach ( (array) ( $request['access']['roles'] ?? array() ) as $role => $list ) {
			if ( get_role( $role ) ) {
				$clean['roles'][ $role ] = array_values( array_intersect( (array) $list, $types ) );
			}
		}
		foreach ( (array) ( $request['access']['emails'] ?? array() ) as $email => $list ) {
			if ( ! is_email( $email ) ) {
				throw new \InvalidArgumentException( "«{$email}» no es un email válido." );
			}
			$clean['emails'][ strtolower( $email ) ] = array_values( array_intersect( (array) $list, $types ) );
		}
		$in      = (array) $request['invoice'];
		$invoice = array( 'logo' => esc_url_raw( (string) ( $in['logo'] ?? '' ) ), 'footer' => sanitize_textarea_field( (string) ( $in['footer'] ?? '' ) ) );
		foreach ( array( 'title', 'company', 'tax_id' ) as $key ) {
			$invoice[ $key ] = sanitize_text_field( (string) ( $in[ $key ] ?? '' ) );
		}
		update_option( 'gmas_access', $clean );
		update_option( 'gmas_invoice', $invoice );
		return self::settings();
	}

	private static function save_export( $request ) {
		$type  = self::type( $request );
		$name  = sanitize_text_field( (string) $request['name'] );
		$email = sanitize_email( (string) $request['email'] );
		if ( '' === $name || ! is_email( $email ) || ! in_array( $request['every'], array( 'daily', 'weekly', 'gmas_monthly' ), true ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $request['time'] ) ) {
			throw new \InvalidArgumentException( 'Complete nombre, email, frecuencia y hora.' );
		}
		$query = (array) $request['query'];
		( new Query( $type, $query ) )->count();
		$export = array( 'id' => strtolower( wp_generate_password( 10, false ) ), 'name' => $name, 'type' => $type, 'email' => $email, 'every' => $request['every'], 'time' => $request['time'], 'query' => $query, 'cols' => array_map( 'strval', (array) $request['cols'] ), 'user_id' => get_current_user_id(), 'last' => '' );
		Output::save_export( $export );
		return array_intersect_key( $export, array_flip( array( 'id', 'name', 'every', 'time', 'email', 'last' ) ) );
	}

	private static function delete_export( $request ) {
		$export = Output::exports()[ $request['id'] ] ?? null;
		if ( ! $export || ( get_current_user_id() !== $export['user_id'] && ! current_user_can( 'manage_options' ) ) ) {
			throw new \RuntimeException( 'Exportación no encontrada.' );
		}
		Output::delete_export( $request['id'] );
		return array( 'deleted' => true );
	}
}
