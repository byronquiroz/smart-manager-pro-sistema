<?php
/**
 * Pruebas de integración. SOLO en un sitio de pruebas: crea y elimina datos.
 * Uso: wp eval-file wp-content/plugins/gestor-masivo/tests/integration.php
 */
use GestorMasivo\Tasks;
use GestorMasivo\Schema;

$GLOBALS['ok'] = 0;
$GLOBALS['ko'] = 0;
function t( $name, $cond, $info = null ) {
	$GLOBALS[ $cond ? 'ok' : 'ko' ]++;
	if ( ! $cond ) {
		echo "FALLA: $name " . wp_json_encode( $info, JSON_UNESCAPED_UNICODE ) . "\n";
	}
}
function api( $method, $path, $body = array() ) {
	$r = new WP_REST_Request( $method, '/gestor-masivo/v1' . $path );
	foreach ( $body as $k => $v ) {
		$r->set_param( $k, $v );
	}
	Schema::flush();
	return json_decode( wp_json_encode( rest_do_request( $r )->get_data() ), true );
}
function rule( $f, $op, $v = '' ) {
	return array( 'groups' => array( array( 'op' => 'and', 'rules' => array( array( 'field' => $f, 'op' => $op, 'value' => $v ) ) ) ) );
}
function ids( $type, $args ) {
	$r = api( 'POST', '/rows', array( 'type' => $type, 'per_page' => 200 ) + $args );
	return isset( $r['rows'] ) ? wp_list_pluck( $r['rows'], 'id' ) : $r;
}
function finish( $task ) {
	for ( $i = 0; $i < 50 && 'running' === ( $task['status'] ?? '' ); $i++ ) {
		$task = api( 'POST', "/tasks/{$task['id']}/run" );
	}
	return $task;
}
function bulk( $type, $ids, $actions, $extra = array() ) {
	return finish( api( 'POST', '/tasks', array( 'type' => $type, 'kind' => 'bulk', 'ids' => $ids, 'actions' => $actions ) + $extra ) );
}
function undo( $task ) {
	return finish( api( 'POST', "/tasks/{$task['id']}/undo" ) );
}
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
$u = strtolower( wp_generate_password( 6, false ) );

/* Datos */
$cat   = wp_insert_term( "Ropa $u", 'product_cat' )['term_id'];
$child = wp_insert_term( "Poleras $u", 'product_cat', array( 'parent' => $cat ) )['term_id'];
$p     = array();
foreach ( array( array( 'Uno', '100', '80', $cat ), array( 'Dos', '19.99', '', $child ), array( 'Tres', '', '', 0 ) ) as $i => $d ) {
	$x = new WC_Product_Simple();
	$x->set_name( "{$d[0]} $u" );
	$x->set_sku( "$u-$i" );
	$x->set_regular_price( $d[1] );
	$x->set_sale_price( $d[2] );
	$x->set_category_ids( array_filter( array( $d[3] ) ) );
	$x->set_manage_stock( $i < 2 );
	$x->set_stock_quantity( $i < 2 ? 5 + $i : null );
	$p[] = $x->save();
}
if ( ! taxonomy_exists( 'pa_talla' ) ) {
	if ( ! wc_attribute_taxonomy_id_by_name( 'talla' ) ) {
		wc_create_attribute( array( 'name' => 'Talla', 'slug' => 'talla' ) );
	}
	register_taxonomy( 'pa_talla', 'product' );
}
$s  = term_exists( 'S', 'pa_talla' ) ?: wp_insert_term( 'S', 'pa_talla' );
$m  = term_exists( 'M', 'pa_talla' ) ?: wp_insert_term( 'M', 'pa_talla' );
$at = new WC_Product_Attribute();
$at->set_id( wc_attribute_taxonomy_id_by_name( 'pa_talla' ) );
$at->set_name( 'pa_talla' );
$at->set_options( array( (int) $s['term_id'], (int) $m['term_id'] ) );
$at->set_variation( true );
$v = new WC_Product_Variable();
$v->set_name( "Variable $u" );
$v->set_attributes( array( $at ) );
$v->set_category_ids( array( $child ) );
$var = $v->save();
$vs  = array();
foreach ( array( 's' => 10, 'm' => 12 ) as $slug => $price ) {
	$y = new WC_Product_Variation();
	$y->set_parent_id( $var );
	$y->set_attributes( array( 'pa_talla' => $slug ) );
	$y->set_regular_price( $price );
	$vs[] = $y->save();
}

/* Búsqueda y filtros */
$q = array( 'search' => $u );
t( 'busqueda', array( $var, $p[2], $p[1], $p[0] ) === ids( 'product', $q ), ids( 'product', $q ) );
t( 'variaciones junto al padre', array( $var, $vs[0], $vs[1] ) === array_slice( ids( 'product', $q + array( 'variations' => true ) ), 0, 3 ), ids( 'product', $q + array( 'variations' => true ) ) );
t( 'precio >', array( $p[0] ) === ids( 'product', $q + array( 'filter' => rule( 'regular_price', 'gt', '20' ) ) ) );
t( 'precio decimal =', array( $p[1] ) === ids( 'product', $q + array( 'filter' => rule( 'regular_price', 'eq', '19.99' ) ) ) );
t( 'precio entre', array( $p[1], $p[0] ) === ids( 'product', $q + array( 'filter' => rule( 'regular_price', 'between', array( 10, 100 ) ) ) ) );
t( 'categoria incluye hijas', array( $var, $p[1], $p[0] ) === ids( 'product', $q + array( 'filter' => rule( 'category_ids', 'has', array( $cat ) ) ) ) );
t( 'categoria en variaciones', 5 === count( ids( 'product', $q + array( 'variations' => true, 'filter' => rule( 'category_ids', 'has', array( $cat ) ) ) ) ) );
t( 'no tiene categoria', array( $p[2] ) === ids( 'product', $q + array( 'filter' => rule( 'category_ids', 'not_has', array( $cat ) ) ) ) );
t( 'bool', array( $var, $p[2] ) === ids( 'product', $q + array( 'filter' => rule( 'manage_stock', 'eq', false ) ) ) );
t( 'tipo', array( $var ) === ids( 'product', $q + array( 'filter' => rule( 'type', 'eq', 'variable' ) ) ) );
t( 'orden precio', $p[0] === ids( 'product', $q + array( 'sort' => 'regular_price', 'dir' => 'desc' ) )[0] );
$or = array( 'op' => 'or', 'groups' => array( rule( 'sku', 'ends', '-0' )['groups'][0], rule( 'sku', 'ends', '-2' )['groups'][0] ) );
t( 'OR', array( $p[2], $p[0] ) === ids( 'product', $q + array( 'filter' => $or ) ) );
t( 'filtro invalido es error', isset( ids( 'product', array( 'filter' => rule( 'nada', 'eq', 1 ) ) )['code'] ) );
t( 'filtro sin valor es error', isset( ids( 'product', array( 'filter' => rule( 'regular_price', 'gt', '' ) ) )['code'] ) );
t( 'literal % en texto', array() === ids( 'product', $q + array( 'filter' => rule( 'name', 'contains', '%' ) ) ) );
t( 'inyeccion', array() === ids( 'product', $q + array( 'filter' => rule( 'name', 'eq', "' OR 1=1 -- " ) ) ) );

/* Edición en línea */
$r = api( 'POST', '/save', array( 'type' => 'product', 'rows' => array( array( 'id' => $p[0], 'values' => array( 'name' => "Uno \"b\\c\" $u", 'stock_quantity' => 9 ) ), array( 'id' => $p[1], 'values' => array( 'regular_price' => 'abc' ) ) ) ) );
t( 'inline: guarda y reporta error', 1 === count( $r['errors'] ) && 9 === wc_get_product( $p[0] )->get_stock_quantity(), $r );
t( 'inline: comillas y barras', "Uno \"b\\c\" $u" === wc_get_product( $p[0] )->get_name(), wc_get_product( $p[0] )->get_name() );
undo( array( 'id' => $r['task_id'] ) );
t( 'inline: deshacer', "Uno $u" === wc_get_product( $p[0] )->get_name() && 5 === wc_get_product( $p[0] )->get_stock_quantity() );
$r = api( 'POST', '/save', array( 'type' => 'product', 'rows' => array( array( 'id' => $p[0], 'values' => array( 'name' => 'X', 'sale_price' => 500 ) ) ) ) );
t( 'todo o nada', $r['errors'] && "Uno $u" === wc_get_product( $p[0] )->get_name() );
$r = api( 'POST', '/save', array( 'type' => 'product', 'rows' => array( array( 'id' => $p[0], 'values' => array( 'sku' => "$u-1" ) ) ) ) );
t( 'SKU duplicado', 1 === count( $r['errors'] ), $r );
$log = api( 'GET', "/stock/{$p[0]}" );
t( 'registro de stock', count( $log ) >= 2 && '5' === $log[0][2], $log );

/* Edición masiva */
$b = bulk( 'product', $p, array( array( 'field' => 'regular_price', 'op' => 'inc_pct', 'value' => 10 ), array( 'field' => 'name', 'op' => 'append', 'value' => '!' ), array( 'field' => 'category_ids', 'op' => 'add', 'value' => array( $child ) ) ) );
t( 'masiva: terminada', 'done' === $b['status'] && 3 === $b['done'], $b );
t( 'masiva: +10%', '110' === wc_get_product( $p[0] )->get_regular_price() && '21.99' === wc_get_product( $p[1] )->get_regular_price() && '' === wc_get_product( $p[2] )->get_regular_price(), wc_get_product( $p[1] )->get_regular_price() );
t( 'masiva: agrega categoria', 2 === count( wc_get_product( $p[0] )->get_category_ids() ) );
$again = api( 'POST', "/tasks/{$b['id']}/run" );
t( 'no se aplica dos veces', '110' === wc_get_product( $p[0] )->get_regular_price() && 'done' === $again['status'] );
$x = wc_get_product( $p[1] );
$x->set_regular_price( '55' );
$x->save();
$un = undo( $b );
t( 'deshacer: exacto', '100' === wc_get_product( $p[0] )->get_regular_price() && "Uno $u" === wc_get_product( $p[0] )->get_name() && array( $cat ) === wc_get_product( $p[0] )->get_category_ids() );
t( 'deshacer: respeta cambio posterior', '55' === wc_get_product( $p[1] )->get_regular_price() && "Dos $u" === wc_get_product( $p[1] )->get_name() && 1 === $un['failed'], $un );
undo( $un );
t( 'rehacer', '110' === wc_get_product( $p[0] )->get_regular_price() );
$b = bulk( 'product', array( $p[0] ), array( array( 'field' => 'sale_price', 'op' => 'copy', 'value' => 'regular_price' ), array( 'field' => 'sale_price', 'op' => 'dec_pct', 'value' => 50 ), array( 'field' => 'date_on_sale_to', 'op' => 'set', 'value' => '2030-01-31' ) ) );
t( 'copiar campo y encadenar', '55' === wc_get_product( $p[0] )->get_sale_price(), $b );
t( 'filtro por fecha de rebaja', array( $p[0] ) === ids( 'product', $q + array( 'filter' => rule( 'date_on_sale_to', 'eq', '2030-01-31' ) ) ) );
$b = bulk( 'product', array( $var, $vs[0], $vs[1] ), array( array( 'field' => 'regular_price', 'op' => 'inc', 'value' => 5 ) ) );
t( 'variaciones: precio', '15' === wc_get_product( $vs[0] )->get_regular_price() && 0 === $b['failed'], $b );
wc_deferred_product_sync( $var );
WC_Product_Variable::sync( $var );
t( 'variable: rango', 15.0 === (float) wc_get_product( $var )->get_variation_price( 'min' ), wc_get_product( $var )->get_variation_price( 'min' ) );
$b = bulk( 'product', array( $p[0] ), array( array( 'field' => 'attr:pa_talla', 'op' => 'add', 'value' => array( (int) $s['term_id'] ) ), array( 'field' => 'stock_quantity', 'op' => 'clear' ), array( 'field' => 'manage_stock', 'op' => 'set', 'value' => false ) ) );
t( 'atributo', 'S' === wc_get_product( $p[0] )->get_attribute( 'pa_talla' ), $b );
$un = undo( $b );
t( 'deshacer atributo y stock', '' === wc_get_product( $p[0] )->get_attribute( 'pa_talla' ) && 5 === wc_get_product( $p[0] )->get_stock_quantity(), array( $un, wc_get_product( $p[0] )->get_stock_quantity() ) );
t( 'sin alcance es error', isset( api( 'POST', '/tasks', array( 'type' => 'product', 'kind' => 'trash' ) )['code'] ) );

/* Producto como los de la tienda: HTML en el nombre y atributo propio */
$at = new WC_Product_Attribute();
$at->set_name( 'COLOR' );
$at->set_options( array( 'AZUL', 'NEGRO' ) );
$at->set_variation( true );
$z = new WC_Product_Variable();
$z->set_name( "<b>VESTIDO</b> <h5>COD-Z$u</h5>" );
$z->set_sku( "ZP$u" );
$z->set_attributes( array( $at ) );
$zid = $z->save();
$zv  = array();
foreach ( array( 'AZUL' => 4, 'NEGRO' => 8 ) as $color => $qty ) {
	$y = new WC_Product_Variation();
	$y->set_parent_id( $zid );
	$y->set_attributes( array( 'color' => $color ) );
	$y->set_regular_price( 9990 );
	$y->set_sale_price( 7990 );
	$y->set_manage_stock( true );
	$y->set_stock_quantity( $qty );
	$zv[] = $y->save();
}
$rows = api( 'POST', '/rows', array( 'type' => 'product', 'variations' => true, 'search' => "ZP$u" ) )['rows'];
t( 'variaciones bajo el producto', array( $zid, $zv[0], $zv[1] ) === wp_list_pluck( $rows, 'id' ), $rows );
t( 'variación: precio, stock, etiqueta', '9990' === $rows[1]['regular_price'] && '7990' === $rows[1]['sale_price'] && '4' === $rows[1]['stock_quantity'] && 'AZUL' === $rows[1]['_variation'], $rows[1] );
t( 'atributos', 'COLOR: AZUL | NEGRO' === $rows[0]['attributes'] && 'COLOR: AZUL' === $rows[1]['attributes'], array( $rows[0]['attributes'], $rows[1]['attributes'] ) );
$b = bulk( 'product', array( $zid, $zv[0], $zv[1] ), array( array( 'field' => 'regular_price', 'op' => 'set', 'value' => 11990 ), array( 'field' => 'category_ids', 'op' => 'add', 'value' => array( $cat ) ) ) );
t( 'masiva mixta', 0 === $b['failed'] && '11990' === wc_get_product( $zv[1] )->get_regular_price() && in_array( $cat, wc_get_product( $zid )->get_category_ids(), true ), $b );
wp_delete_post( $zid, true );

/* Programada */
$when = wp_date( 'Y-m-d\TH:i', time() + 7200 );
$b    = api( 'POST', '/tasks', array( 'type' => 'product', 'kind' => 'bulk', 'query' => $q + array( 'filter' => rule( 'sku', 'ends', '-2' ) ), 'actions' => array( array( 'field' => 'featured', 'op' => 'set', 'value' => true ) ), 'run_at' => $when ) );
t( 'programada en cron', 'scheduled' === $b['status'] && wp_next_scheduled( 'gmas_run_task', array( $b['id'] ) ) > time(), $b );
wp_set_current_user( 0 );
do_action( 'gmas_run_task', $b['id'] );
wp_set_current_user( $admin->ID );
t( 'programada ejecuta', wc_get_product( $p[2] )->get_featured(), api( 'GET', '/tasks' )[0] );
t( 'filtro destacado', array( $p[2] ) === ids( 'product', $q + array( 'filter' => rule( 'featured', 'eq', true ) ) ) );

/* Duplicar, papelera, restaurar */
$b = finish( api( 'POST', '/tasks', array( 'type' => 'product', 'kind' => 'duplicate', 'ids' => array( $p[1] ) ) ) );
t( 'duplicar', 5 === count( ids( 'product', $q ) ), $b );
undo( $b );
t( 'deshacer duplicado', 4 === count( ids( 'product', $q ) ) );
$b = finish( api( 'POST', '/tasks', array( 'type' => 'product', 'kind' => 'trash', 'ids' => array( $p[1], $var ) ) ) );
t( 'papelera', 2 === count( ids( 'product', $q + array( 'variations' => true ) ) ), $b );
undo( $b );
t( 'restaurar', 'publish' === get_post_status( $p[1] ) && 6 === count( ids( 'product', $q + array( 'variations' => true ) ) ), ids( 'product', $q + array( 'variations' => true ) ) );

/* Importación */
$antes = wc_get_product( $p[1] )->get_name();
$r = api( 'POST', '/save', array( 'type' => 'product', 'kind' => 'import', 'auto_sku' => true, 'rows' => array( array( 'ref' => 2, 'values' => array( 'sku' => "$u-1", 'name' => "Dos imp $u", 'type' => 'Producto simple' ) ), array( 'ref' => 3, 'values' => array( 'name' => "Nuevo $u", 'regular_price' => '12,5', 'category_ids' => "Ropa $u > Poleras $u", 'status' => 'publish' ) ), array( 'ref' => 4, 'values' => array( 'name' => 'Malo', 'category_ids' => 'No existe' ) ) ) ) );
$new = wc_get_product( $r['saved'][3] ?? 0 );
t( 'importar: actualiza por SKU', "Dos imp $u" === wc_get_product( $p[1] )->get_name(), $r );
t( 'importar: crea', $new && '12.5' === $new->get_regular_price() && array( $child ) === $new->get_category_ids() && $new->get_sku(), $r );
t( 'importar: error no deja basura', 1 === count( $r['errors'] ) && array() === ids( 'product', array( 'filter' => rule( 'name', 'eq', 'Producto nuevo' ) ) ), $r );
undo( array( 'id' => $r['task_id'] ) );
t( 'deshacer importación', 'trash' === get_post_status( $new->get_id() ) && $antes === wc_get_product( $p[1] )->get_name(), array( $antes, wc_get_product( $p[1] )->get_name(), get_post_status( $new->get_id() ) ) );

/* Pedidos */
$cust  = wp_insert_user( array( 'user_login' => "cli$u", 'user_pass' => 'x', 'user_email' => "cli$u@example.com", 'role' => 'customer' ) );
$order = wc_create_order( array( 'customer_id' => $cust ) );
$order->add_product( wc_get_product( $p[0] ), 2 );
$order->set_address( array( 'first_name' => 'Ana', 'last_name' => "Pérez$u", 'email' => "ana$u@example.com", 'country' => 'CL' ), 'billing' );
$order->set_date_created( '2024-03-10 23:30:00' );
$order->calculate_totals();
$oid = $order->save();
t( 'pedido: nombre + apellido', array( $oid ) === ids( 'shop_order', array( 'search' => "ana pérez$u" ) ), ids( 'shop_order', array( 'search' => "ana pérez$u" ) ) );
$row = api( 'POST', '/rows', array( 'type' => 'shop_order', 'filter' => rule( 'id', 'in', $oid ) ) )['rows'][0];
t( 'pedido: lectura', 'wc-pending' === $row['status'] && 110.0 === (float) $row['total'] && false !== strpos( $row['items'], '× 2' ), $row );
t( 'pedido: fecha', in_array( $oid, ids( 'shop_order', array( 'filter' => rule( 'date_created', 'eq', substr( $row['date_created'], 0, 10 ) ) ) ), true ), $row['date_created'] );
$b = bulk( 'shop_order', array( $oid ), array( array( 'field' => 'status', 'op' => 'set', 'value' => 'wc-completed' ), array( 'field' => 'billing_city', 'op' => 'set', 'value' => 'Talca' ) ) );
t( 'pedido: estado', 'completed' === wc_get_order( $oid )->get_status() && array( $oid ) === ids( 'shop_order', array( 'search' => $u, 'filter' => rule( 'billing_city', 'eq', 'Talca' ) ) ), $b );
$row = api( 'POST', '/rows', array( 'type' => 'user', 'search' => "cli$u" ) )['rows'][0];
t( 'cliente: LTV', 110.0 === (float) $row['total_spent'] && 1 === (int) $row['orders_count'] && $row['last_order'], $row );
undo( $b );
t( 'pedido: deshacer', 'pending' === wc_get_order( $oid )->get_status() );
$b = finish( api( 'POST', '/tasks', array( 'type' => 'shop_order', 'kind' => 'trash', 'ids' => array( $oid ) ) ) );
t( 'pedido: papelera', array() === ids( 'shop_order', array( 'filter' => rule( 'id', 'in', $oid ) ) ), $b );
$un = undo( $b );
t( 'pedido: restaurar', array( $oid ) === ids( 'shop_order', array( 'filter' => rule( 'id', 'in', $oid ) ) ), $un );

/* Cupones, entradas, términos, usuarios */
$r = api( 'POST', '/save', array( 'type' => 'shop_coupon', 'rows' => array( array( 'id' => 0, 'ref' => 'n1', 'values' => array( 'code' => "promo$u", 'discount_type' => 'percent', 'amount' => 15, 'date_expires' => '2030-05-01' ) ) ) ) );
$c = $r['saved']['n1'] ?? 0;
t( 'cupon: crear', $c && 15.0 === (float) ( new WC_Coupon( $c ) )->get_amount(), $r );
t( 'cupon: filtro caducidad', in_array( $c, ids( 'shop_coupon', array( 'filter' => rule( 'date_expires', 'gt', '2030-04-30' ) ) ), true ) );
$b = finish( api( 'POST', '/tasks', array( 'type' => 'shop_coupon', 'kind' => 'duplicate', 'ids' => array( $c ) ) ) );
t( 'cupon: duplicar', wc_get_coupon_id_by_code( "promo$u-copia" ) || 2 === count( ids( 'shop_coupon', array( 'search' => $u ) ) ), $b );
$post = wp_insert_post( array( 'post_title' => "Nota $u", 'post_status' => 'publish', 'post_date' => '2024-01-01 10:00:00' ) );
update_post_meta( $post, 'color', 'rojo' );
update_post_meta( $post, 'lista', array( 1, 2 ) );
delete_transient( 'gmas_meta_' . md5( 'postpost' ) );
$b = bulk( 'post', array( $post ), array( array( 'field' => 'meta:color', 'op' => 'replace', 'value' => 'rojo', 'value2' => 'azul' ), array( 'field' => 'post_date', 'op' => 'days', 'value' => 3 ) ) );
t( 'entrada: meta y fecha', 'azul' === get_post_meta( $post, 'color', true ) && '2024-01-04 10:00:00' === get_post( $post )->post_date, $b );
$b = bulk( 'post', array( $post ), array( array( 'field' => 'meta:lista', 'op' => 'set', 'value' => 'x' ) ) );
t( 'entrada: meta estructurada protegida', 1 === $b['failed'] && array( 1, 2 ) === get_post_meta( $post, 'lista', true ), $b );
$r = api( 'POST', '/save', array( 'type' => 'tax:product_cat', 'rows' => array( array( 'id' => $child, 'values' => array( 'name' => "Camisas $u" ) ), array( 'id' => $cat, 'values' => array( 'parent' => $child ) ) ) ) );
t( 'termino: renombra y evita ciclo', "Camisas $u" === get_term( $child )->name && 1 === count( $r['errors'] ), $r );
t( 'usuario: filtro rol', in_array( $cust, ids( 'user', array( 'search' => $u, 'filter' => rule( 'role', 'eq', 'customer' ) ) ), true ) );

/* CSV */
$h = fopen( 'php://memory', 'w+' );
$x = wc_get_product( $p[1] );
$x->set_name( '=HYPERLINK("x")' );
$x->save();
$n = GestorMasivo\Output::write_csv( $h, 'product', new GestorMasivo\Query( 'product', array( 'filter' => rule( 'id', 'in', $p ) ) ), null, array( 'name', 'category_ids', 'regular_price' ) );
rewind( $h );
$csv = stream_get_contents( $h );
t( 'csv: filas y sin fórmulas', 3 === $n && false !== strpos( $csv, "'=HYPERLINK" ) && false !== strpos( $csv, "Ropa $u" ), $csv );
$sent = null;
add_filter( 'pre_wp_mail', function ( $null, $a ) use ( &$sent ) { $sent = array( $a['to'], file_get_contents( $a['attachments'][0] ), $a['attachments'][0] ); return true; }, 10, 2 );
$e = api( 'POST', '/exports', array( 'type' => 'shop_order', 'name' => 'Diario', 'email' => 'yo@example.com', 'every' => 'daily', 'time' => '08:15', 'query' => array(), 'cols' => array( 'status', 'total' ) ) );
do_action( 'gmas_scheduled_export', $e['id'] );
t( 'exportación programada', 'yo@example.com' === $sent[0] && false !== strpos( $sent[1], 'Total' ) && ! file_exists( $sent[2] ), array( $e, $sent ) );
api( 'DELETE', "/exports/{$e['id']}" );
t( 'exportación borrada', false === wp_next_scheduled( 'gmas_scheduled_export', array( $e['id'] ) ) );

/* Permisos */
$sm = wp_insert_user( array( 'user_login' => "ger$u", 'user_pass' => 'x', 'user_email' => "ger$u@example.com", 'role' => 'shop_manager' ) );
wp_set_current_user( $sm );
t( 'gerente: productos sí', ! isset( api( 'POST', '/rows', array( 'type' => 'product' ) )['code'] ) );
t( 'gerente: usuarios no', isset( api( 'POST', '/rows', array( 'type' => 'user' ) )['code'] ) );
t( 'gerente: ajustes no', isset( api( 'GET', '/settings' )['code'] ) );
t( 'gerente: no ve tareas ajenas', array() === api( 'GET', '/tasks' ) );
t( 'gerente: no deshace tareas ajenas', isset( api( 'POST', "/tasks/{$b['id']}/undo" )['code'] ) );
update_option( 'gmas_access', array( 'roles' => array( 'shop_manager' => array( 'user', 'product' ) ), 'emails' => array() ) );
$r = api( 'POST', '/save', array( 'type' => 'user', 'rows' => array( array( 'id' => $cust, 'values' => array( 'role' => 'administrator' ) ), array( 'id' => $admin->ID, 'values' => array( 'user_email' => 'h@example.com' ) ) ) ) );
t( 'gerente: no escala privilegios', ( $r['errors'] ?? 0 ) && 2 === count( $r['errors'] ) && ! user_can( $cust, 'manage_options' ) && 'h@example.com' !== get_userdata( $admin->ID )->user_email, $r );
delete_option( 'gmas_access' );
wp_set_current_user( $cust );
t( 'cliente: nada', isset( api( 'POST', '/rows', array( 'type' => 'product' ) )['code'] ) && isset( api( 'GET', '/tasks' )['code'] ) );

echo "{$GLOBALS['ok']} correctas, {$GLOBALS['ko']} fallidas\n";
