<?php
defined( 'ABSPATH' ) || exit;
/** @var WC_Order[] $orders @var array $set @var array $store */
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<title><?php echo esc_html( $set['title'] . 's (' . count( $orders ) . ')' ); ?></title>
<style>
body{font:13px/1.5 system-ui,sans-serif;color:#1d2327;margin:0;background:#eee}
.bar{position:sticky;top:0;background:#1d2327;color:#fff;padding:10px 20px}
.bar button{font:inherit;padding:6px 14px;margin-right:12px;cursor:pointer}
.page{background:#fff;max-width:760px;margin:20px auto;padding:40px;box-sizing:border-box}
header,.parties{display:flex;justify-content:space-between;gap:30px;margin-bottom:28px}
h1{font-size:24px;margin:0 0 6px}h2{font-size:12px;color:#646970;margin:0 0 4px}
header>div:last-child{text-align:right}header img{max-height:70px;max-width:240px}
table{width:100%;border-collapse:collapse}th{text-align:left;border-bottom:2px solid #1d2327;padding:6px}
td{border-bottom:1px solid #dcdcde;padding:8px 6px;vertical-align:top}.n{text-align:right;white-space:nowrap}
.totals{margin:16px 0 0 auto;width:55%}.totals th{border:0;font-weight:400}.totals td{border:0;text-align:right}
.totals tr:last-child>*{font-weight:700;border-top:2px solid #1d2327}
footer{margin-top:36px;color:#646970;text-align:center;white-space:pre-line}
small{color:#646970}
@media print{body{background:#fff}.bar{display:none}.page{margin:0;max-width:none;padding:0;break-after:page}.page:last-child{break-after:auto}tr{break-inside:avoid}}
</style>
</head>
<body>
<div class="bar"><button onclick="window.print()">Imprimir / Guardar como PDF</button><?php echo esc_html( 1 === count( $orders ) ? '1 pedido' : count( $orders ) . ' pedidos' ); ?></div>
<?php foreach ( $orders as $order ) : ?>
<section class="page">
	<header>
		<div>
			<?php if ( $set['logo'] ) : ?><img src="<?php echo esc_url( $set['logo'] ); ?>" alt=""><br><?php endif; ?>
			<strong><?php echo esc_html( $set['company'] ); ?></strong><br>
			<?php echo $set['tax_id'] ? esc_html( $set['tax_id'] ) . '<br>' : ''; ?>
			<?php echo implode( '<br>', array_map( 'esc_html', $store ) ); ?>
		</div>
		<div>
			<h1><?php echo esc_html( $set['title'] ); ?></h1>
			Pedido n.º <?php echo esc_html( $order->get_order_number() ); ?><br>
			<?php echo $order->get_date_created() ? esc_html( wc_format_datetime( $order->get_date_created() ) ) : ''; ?><br>
			<?php echo esc_html( $order->get_payment_method_title() ); ?>
		</div>
	</header>
	<div class="parties">
		<div><h2>Cliente</h2><?php echo wp_kses_post( $order->get_formatted_billing_address( '—' ) ); ?><br><?php echo esc_html( $order->get_billing_email() ); ?><br><?php echo esc_html( $order->get_billing_phone() ); ?></div>
		<?php if ( $order->has_shipping_address() ) : ?><div><h2>Enviar a</h2><?php echo wp_kses_post( $order->get_formatted_shipping_address() ); ?></div><?php endif; ?>
	</div>
	<table>
		<thead><tr><th>Producto</th><th class="n">Cantidad</th><th class="n">Importe</th></tr></thead>
		<tbody>
		<?php foreach ( $order->get_items() as $item ) : $product = $item->get_product(); ?>
			<tr>
				<td><?php echo esc_html( $item->get_name() ); ?><?php echo $product && $product->get_sku() ? '<br><small>SKU: ' . esc_html( $product->get_sku() ) . '</small>' : ''; ?></td>
				<td class="n"><?php echo esc_html( $item->get_quantity() ); ?></td>
				<td class="n"><?php echo wp_kses_post( $order->get_formatted_line_subtotal( $item ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<table class="totals">
		<?php foreach ( $order->get_order_item_totals() as $key => $line ) : if ( 'payment_method' === $key ) { continue; } ?>
			<tr><th><?php echo wp_kses_post( $line['label'] ); ?></th><td><?php echo wp_kses_post( $line['value'] ); ?></td></tr>
		<?php endforeach; ?>
	</table>
	<?php if ( $order->get_customer_note() ) : ?><p><strong>Nota:</strong> <?php echo esc_html( $order->get_customer_note() ); ?></p><?php endif; ?>
	<footer><?php echo esc_html( $set['footer'] ); ?></footer>
</section>
<?php endforeach; ?>
</body>
</html>
