<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB -- tablas propias; los valores pasan por prepare().

/** Tareas (con historial por campo para deshacer), cola de registros y registro de stock. */
class Tasks {
	private static $stock_context = '';

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'gmas_' . $name;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table( 'tasks' ) . " (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
title varchar(200) NOT NULL DEFAULT '',
kind varchar(20) NOT NULL,
type varchar(64) NOT NULL,
status varchar(20) NOT NULL,
total int(11) NOT NULL DEFAULT 0,
done int(11) NOT NULL DEFAULT 0,
failed int(11) NOT NULL DEFAULT 0,
errors longtext NULL,
payload longtext NULL,
source_id bigint(20) unsigned NOT NULL DEFAULT 0,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
run_at datetime NULL,
created_at datetime NOT NULL,
finished_at datetime NULL,
PRIMARY KEY  (id),
KEY user_id (user_id)
) $charset;
CREATE TABLE " . self::table( 'details' ) . " (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
task_id bigint(20) unsigned NOT NULL,
record_id bigint(20) unsigned NOT NULL,
field varchar(191) NOT NULL,
prev longtext NULL,
next longtext NULL,
undone tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
KEY task_record (task_id,record_id)
) $charset;
CREATE TABLE " . self::table( 'queue' ) . " (
task_id bigint(20) unsigned NOT NULL,
record_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (task_id,record_id)
) $charset;
CREATE TABLE " . self::table( 'presets' ) . " (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
kind varchar(20) NOT NULL,
type varchar(64) NOT NULL,
name varchar(200) NOT NULL,
data longtext NOT NULL,
shared tinyint(1) NOT NULL DEFAULT 0,
user_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
KEY type (type)
) $charset;
CREATE TABLE " . self::table( 'stock_log' ) . " (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
product_id bigint(20) unsigned NOT NULL,
prev varchar(32) NULL,
next varchar(32) NULL,
source varchar(100) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY product_id (product_id)
) $charset;"
		);
		update_option( 'gmas_db_version', VERSION );
	}

	public static function hooks() {
		add_action( 'gmas_run_task', array( __CLASS__, 'cron' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'log_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'log_stock' ) );
	}

	/* ---------- Registro de stock ---------- */

	public static function log_stock( $product ) {
		global $wpdb;
		$table = self::table( 'stock_log' );
		$next  = $product->get_stock_quantity( 'edit' );
		$prev  = $wpdb->get_var( $wpdb->prepare( "SELECT next FROM $table WHERE product_id=%d ORDER BY id DESC LIMIT 1", $product->get_id() ) );
		if ( null !== $prev && (float) $prev === (float) $next ) {
			return;
		}
		$source = self::$stock_context;
		if ( ! $source ) {
			$source = defined( 'REST_REQUEST' ) && REST_REQUEST ? 'API / tienda' : ( wp_doing_cron() ? 'Tarea programada' : ( is_admin() ? 'Administración' : 'Tienda' ) );
		}
		$wpdb->insert( $table, array( 'product_id' => $product->get_id(), 'prev' => $prev, 'next' => $next, 'source' => $source, 'user_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ) ) );
	}

	/* ---------- Creación ---------- */

	public static function create( $kind, $type, $title, $payload = array(), $extra = array() ) {
		global $wpdb;
		$row = array_merge(
			array(
				'title'      => mb_substr( $title, 0, 200 ),
				'kind'       => $kind,
				'type'       => $type,
				'status'     => 'pending',
				'payload'    => wp_json_encode( $payload ),
				'user_id'    => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			$extra
		);
		if ( ! $wpdb->insert( self::table( 'tasks' ), $row ) ) {
			throw new \RuntimeException( 'No se pudo guardar la tarea.' );
		}
		return self::get( $wpdb->insert_id );
	}

	public static function get( $id ) {
		global $wpdb;
		$task = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'tasks' ) . ' WHERE id=%d', $id ) );
		if ( $task ) {
			$task->payload = json_decode( (string) $task->payload, true );
			$task->errors  = $task->errors ? json_decode( $task->errors, true ) : array();
		}
		return $task;
	}

	private static function set( $id, $data ) {
		global $wpdb;
		$wpdb->update( self::table( 'tasks' ), $data, array( 'id' => $id ) );
	}

	/** Congela en la cola los registros afectados. */
	public static function fill_queue( $task ) {
		global $wpdb;
		$queue = self::table( 'queue' );
		$scope = $task->payload['scope'] ?? array();
		if ( isset( $scope['ids'] ) ) {
			foreach ( array_chunk( wp_parse_id_list( $scope['ids'] ), 1000 ) as $chunk ) {
				$wpdb->query( "INSERT IGNORE INTO $queue (task_id,record_id) VALUES " . implode( ',', array_map( function ( $id ) use ( $task ) { return "({$task->id},{$id})"; }, $chunk ) ) );
			}
		} elseif ( isset( $scope['query'] ) ) {
			$query = new Query( $task->type, $scope['query'] );
			if ( false === $wpdb->query( "INSERT IGNORE INTO $queue (task_id,record_id) " . $query->insert_select( $task->id ) ) ) {
				throw new \RuntimeException( 'No se pudieron seleccionar los registros.' );
			}
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $queue WHERE task_id=%d", $task->id ) );
		self::set( $task->id, array( 'total' => $total, 'status' => 'running' ) );
	}

	/** El navegador procesa la tarea; si se cierra, WP-Cron la termina. */
	public static function schedule( $id, $timestamp ) {
		wp_clear_scheduled_hook( 'gmas_run_task', array( (int) $id ) );
		wp_schedule_single_event( $timestamp, 'gmas_run_task', array( (int) $id ) );
	}

	/* ---------- Ejecución ---------- */

	public static function cron( $id ) {
		$task = self::get( $id );
		if ( ! $task || ! in_array( $task->status, array( 'scheduled', 'running', 'pending' ), true ) ) {
			return;
		}
		$previous = get_current_user_id();
		wp_set_current_user( $task->user_id );
		Schema::flush();
		if ( Access::can_open( $task->type ) ) {
			$task = self::run( $id, 25 );
		} else {
			self::set( $id, array( 'status' => 'failed', 'errors' => wp_json_encode( array( array( 0, 'El autor de la tarea ya no tiene acceso a este panel.' ) ) ), 'finished_at' => current_time( 'mysql', true ) ) );
			$task = self::get( $id );
		}
		wp_set_current_user( $previous );
		Schema::flush();
		if ( 'running' === $task->status ) {
			self::schedule( $id, time() + 30 );
		}
	}

	/** Procesa registros durante unos segundos. Un bloqueo evita que el navegador y el cron apliquen lo mismo dos veces. */
	public static function run( $id, $seconds = 6 ) {
		global $wpdb;
		$lock = $wpdb->prefix . 'gmas_task_' . (int) $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return self::get( $id );
		}
		try {
			$task = self::get( $id );
			if ( $task && in_array( $task->status, array( 'pending', 'scheduled' ), true ) ) {
				self::fill_queue( $task );
				$task = self::get( $id );
			}
			if ( ! $task || 'running' !== $task->status ) {
				return $task;
			}
			self::process( $task, microtime( true ) + $seconds );
		} catch ( \Throwable $e ) {
			self::set( $id, array( 'status' => 'failed', 'errors' => wp_json_encode( array( array( 0, $e->getMessage() ) ) ), 'finished_at' => current_time( 'mysql', true ) ) );
			wp_clear_scheduled_hook( 'gmas_run_task', array( (int) $id ) );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return self::get( $id );
	}

	private static function process( $task, $deadline ) {
		global $wpdb;
		$queue  = self::table( 'queue' );
		$engine = new Engine( $task->type );
		$done   = 0;
		$failed = 0;
		$errors = $task->errors;

		self::$stock_context = $task->title;
		do {
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT record_id FROM $queue WHERE task_id=%d ORDER BY record_id LIMIT 25", $task->id ) ) );
			if ( $ids && 'undo' !== $task->kind ) {
				$engine->prime( $ids );
			}
			foreach ( $ids as $record ) {
				// Se retira antes de escribir: ante una caída, es preferible omitir un registro que subir su precio dos veces.
				$wpdb->delete( $queue, array( 'task_id' => $task->id, 'record_id' => $record ) );
				try {
					self::process_record( $task, $engine, $record );
					++$done;
				} catch ( \Throwable $e ) {
					++$failed;
					if ( count( $errors ) < 200 ) {
						$errors[] = array( $record, $e->getMessage() );
					}
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'tasks' ) . ' SET done=done+%d, failed=failed+%d, errors=%s WHERE id=%d', $done, $failed, wp_json_encode( $errors ), $task->id ) );
			$done   = 0;
			$failed = 0;
			// Puede haberse cancelado desde otra ventana.
			$cancelled = 'running' !== $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . self::table( 'tasks' ) . ' WHERE id=%d', $task->id ) );
		} while ( $ids && ! $cancelled && microtime( true ) < $deadline );
		self::$stock_context = '';

		if ( ! $cancelled && ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $queue WHERE task_id=%d LIMIT 1", $task->id ) ) ) {
			self::set( $task->id, array( 'status' => 'done', 'finished_at' => current_time( 'mysql', true ) ) );
			wp_clear_scheduled_hook( 'gmas_run_task', array( (int) $task->id ) );
		}
	}

	private static function process_record( $task, $engine, $record ) {
		switch ( $task->kind ) {
			case 'bulk':
				self::log( $task->id, $record, $engine->apply( $record, $task->payload['actions'] ) );
				break;
			case 'trash':
				if ( $engine->delete( $record ) ) {
					self::log( $task->id, $record, array( array( '__trash', null, null ) ) );
				}
				break;
			case 'delete':
				$engine->delete( $record, true );
				break;
			case 'duplicate':
				self::log( $task->id, $engine->duplicate( $record ), array( array( '__create', null, null ) ) );
				break;
			case 'undo':
				self::undo_record( $task, $engine, $record );
		}
	}

	public static function log( $task_id, $record, $changes ) {
		global $wpdb;
		foreach ( $changes as $change ) {
			$wpdb->insert(
				self::table( 'details' ),
				array( 'task_id' => $task_id, 'record_id' => $record, 'field' => $change[0], 'prev' => wp_json_encode( $change[1] ), 'next' => wp_json_encode( $change[2] ) )
			);
		}
	}

	/* ---------- Deshacer ---------- */

	public static function undo( $task ) {
		global $wpdb;
		$details = self::table( 'details' );
		$count   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT record_id) FROM $details WHERE task_id=%d AND undone=0", $task->id ) );
		if ( ! $count || 'running' === $task->status ) {
			throw new \RuntimeException( $count ? 'La tarea aún se está ejecutando.' : 'No hay cambios que deshacer.' );
		}
		$undo = self::create( 'undo', $task->type, 'Deshacer: ' . $task->title, array(), array( 'source_id' => $task->id, 'status' => 'filling' ) );
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table( 'queue' ) . " (task_id,record_id) SELECT %d, record_id FROM $details WHERE task_id=%d AND undone=0 GROUP BY record_id", $undo->id, $task->id ) );
		self::set( $undo->id, array( 'total' => $count, 'status' => 'running' ) );
		self::schedule( $undo->id, time() + 120 );
		return self::get( $undo->id );
	}

	private static function undo_record( $task, $engine, $record ) {
		global $wpdb;
		$table = self::table( 'details' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE task_id=%d AND record_id=%d AND undone=0 ORDER BY id DESC", $task->source_id, $record ) );
		$back  = array();
		$first = array();
		foreach ( $rows as $row ) {
			if ( '__trash' === $row->field ) {
				$engine->restore( $record );
				self::log( $task->id, $record, array( array( '__create', null, null ) ) );
			} elseif ( '__create' === $row->field ) {
				$engine->delete( $record, ! $engine->supports( 'trash' ) );
				if ( $engine->supports( 'trash' ) ) {
					self::log( $task->id, $record, array( array( '__trash', null, null ) ) );
				}
			} else {
				// Orden inverso: queda el valor más antiguo como destino y el más reciente como valor esperado.
				if ( ! array_key_exists( $row->field, $first ) ) {
					$first[ $row->field ] = json_decode( $row->next, true );
				}
				$back[ $row->field ] = json_decode( $row->prev, true );
			}
		}
		$conflicts = array();
		$handled   = array();
		if ( $back ) {
			$now = $engine->read( $record, array_keys( $back ) );
			foreach ( $first as $field => $expected ) {
				if ( $now && array_key_exists( $field, $now ) && $now[ $field ] !== $expected ) {
					$conflicts[] = Schema::columns( $task->type )[ $field ]['label'];
					unset( $back[ $field ] );
				}
			}
			$handled = $back;
			if ( $back ) {
				// Cantidad y «gestionar stock» se restauran juntas: sin gestión no hay cantidad que escribir.
				if ( isset( $back['manage_stock'] ) && false === $back['manage_stock'] ) {
					unset( $back['stock_quantity'] );
				}
				self::log( $task->id, $record, $engine->update( $record, $back ) );
			}
		}
		foreach ( $rows as $row ) {
			if ( 0 === strpos( $row->field, '__' ) || array_key_exists( $row->field, $handled ) ) {
				$wpdb->update( $table, array( 'undone' => 1 ), array( 'id' => $row->id ) );
			}
		}
		if ( $conflicts ) {
			throw new \RuntimeException( 'No se deshizo (' . implode( ', ', $conflicts ) . '): el valor cambió después de esta tarea.' );
		}
	}

	public static function cancel( $task ) {
		global $wpdb;
		if ( ! in_array( $task->status, array( 'scheduled', 'running', 'pending' ), true ) ) {
			throw new \RuntimeException( 'La tarea ya terminó.' );
		}
		self::set( $task->id, array( 'status' => 'cancelled', 'finished_at' => current_time( 'mysql', true ) ) );
		$wpdb->delete( self::table( 'queue' ), array( 'task_id' => $task->id ) );
		wp_clear_scheduled_hook( 'gmas_run_task', array( (int) $task->id ) );
	}

	public static function finish( $id, $total, $failed, $errors ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'tasks' ) . " SET status='done', total=total+%d, done=done+%d, failed=failed+%d, errors=%s, finished_at=%s WHERE id=%d", $total, $total - $failed, $failed, wp_json_encode( $errors ), current_time( 'mysql', true ), $id ) );
	}

	/** Para el cliente. */
	public static function view( $task ) {
		global $wpdb;
		$types = Schema::types();
		$user  = get_userdata( $task->user_id );
		$undo  = 'delete' !== $task->kind && in_array( $task->status, array( 'done', 'cancelled', 'failed' ), true )
			&& $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::table( 'details' ) . ' WHERE task_id=%d AND undone=0 LIMIT 1', $task->id ) );
		return array(
			'id'       => (int) $task->id,
			'title'    => $task->title,
			'kind'     => $task->kind,
			'type'     => $task->type,
			'panel'    => $types[ $task->type ]['label'] ?? $task->type,
			'status'   => $task->status,
			'total'    => (int) $task->total,
			'done'     => (int) $task->done,
			'failed'   => (int) $task->failed,
			'errors'   => $task->errors,
			'user'     => $user ? $user->display_name : '—',
			'created'  => get_date_from_gmt( $task->created_at, 'Y-m-d H:i' ),
			'run_at'   => $task->run_at ? get_date_from_gmt( $task->run_at, 'Y-m-d H:i' ) : '',
			'can_undo' => (bool) $undo,
		);
	}
}
