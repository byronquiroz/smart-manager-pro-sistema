# Gestor Masivo para WooCommerce

Planilla tipo Excel dentro de WordPress para administrar productos, variaciones, pedidos, cupones, usuarios, entradas, páginas, medios, tipos de contenido propios y taxonomías.

## Instalar

1. Haga una copia de seguridad de la base de datos.
2. En WordPress: **Plugins → Añadir nuevo → Subir plugin** y elija `gestor-masivo.zip`.
3. Active el plugin y abra **Gestor Masivo** en el menú lateral.

Requiere WordPress 6.4, PHP 7.4 y, para los paneles de tienda, WooCommerce 8.2 o superior.

## Qué hace

- **Edición en línea** sin límite: teclado, rangos, copiar y pegar con Excel, rellenar hacia abajo.
- **Edición masiva** de varios campos: establecer, agregar, reemplazar, sumar, restar, porcentaje, redondear, copiar de otro campo o registro, vaciar. Se puede programar y guardar para reutilizar.
- **Filtros** con grupos Y/O, búsqueda rápida, y filtros y vistas guardados (privados o compartidos).
- **Tareas**: cada edición, importación o envío a la papelera queda registrado y se puede deshacer y rehacer. Si un valor cambió después de la tarea, no se pisa y se informa.
- **Duplicar, papelera y eliminar** sobre la selección o todos los resultados.
- **CSV**: exportar, importar (por ID o SKU) y enviar exportaciones por correo en forma periódica.
- **Facturas** de pedidos para imprimir o guardar como PDF desde el navegador.
- **Clientes**: cantidad de pedidos, total gastado y último pedido.
- **Historial de stock** por producto desde la activación.
- **Accesos** por rol o por usuario. Nunca otorgan más permisos de los que WordPress ya da.

## Tenga en cuenta

- La eliminación definitiva no se puede deshacer.
- Cambiar el estado de pedidos (también al deshacer) envía los correos normales de WooCommerce y ajusta stock.
- Lo programado depende de WP-Cron, que solo corre cuando hay visitas. Para horas exactas, configure un cron real en el servidor.
- Los campos personalizados con datos estructurados (arrays) se muestran, pero no se editan.

## Extender

El filtro `gmas_columns` (`$columnas, $tipo`) permite agregar, quitar o modificar columnas.

## Pruebas

Solo en un sitio de pruebas, porque crea y borra datos: `wp eval-file wp-content/plugins/gestor-masivo/tests/integration.php`
