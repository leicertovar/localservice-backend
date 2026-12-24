<?php

/*
|--------------------------------------------------------------------------
| Planes de los proveedores
|--------------------------------------------------------------------------
| Precios en pesos colombianos. La comisión por servicio baja con cada servicio que el mismo
| cliente repite: [primera vez, segunda, tercera en adelante]. Un límite null es "sin límite".
| Los precios y porcentajes son una propuesta por validar con proveedores reales.
*/

return [
    'base' => [
        'nombre' => 'Base', 'precio' => 0, 'lema' => 'Para empezar a recibir clientes',
        'comision_servicio' => [10, 7, 5], 'comision_tienda' => 12,
        'max_servicios' => 5, 'max_productos' => 5, 'prioridad' => 0,
        'inventario' => false, 'recibos' => false, 'factura_electronica' => false, 'clientes' => false,
        'beneficios' => ['Perfil verificado y agenda', '5 servicios y 5 productos', 'Pago protegido'],
    ],
    'impulso' => [
        'nombre' => 'Impulso', 'precio' => 29900, 'lema' => 'Para que te encuentren primero',
        'comision_servicio' => [8, 6, 4], 'comision_tienda' => 8,
        'max_servicios' => null, 'max_productos' => 50, 'prioridad' => 1,
        'inventario' => true, 'recibos' => true, 'factura_electronica' => false, 'clientes' => false,
        'beneficios' => ['Todo lo de Base', 'Prioridad en búsquedas y tienda', '50 productos e inventario', 'Facturas y recibos en PDF'],
    ],
    'negocio' => [
        'nombre' => 'Negocio', 'precio' => 69900, 'lema' => 'Para llevar todo desde aquí',
        'comision_servicio' => [6, 4, 2], 'comision_tienda' => 6,
        'max_servicios' => null, 'max_productos' => null, 'prioridad' => 2,
        'inventario' => true, 'recibos' => true, 'factura_electronica' => true, 'clientes' => true,
        'beneficios' => ['Todo lo de Impulso', 'Factura electrónica (demostración)', 'Clientes, recordatorios y puntos', 'Productos sin límite y reportes'],
    ],
    'equipo' => [
        'nombre' => 'Equipo', 'precio' => 149900, 'lema' => 'Para locales con empleados',
        'comision_servicio' => [5, 3, 0], 'comision_tienda' => 5,
        'max_servicios' => null, 'max_productos' => null, 'prioridad' => 3,
        'inventario' => true, 'recibos' => true, 'factura_electronica' => true, 'clientes' => true,
        'beneficios' => ['Todo lo de Negocio', 'Hasta 10 agendas y permisos (próximamente)', 'Varias sedes y bodegas (próximamente)', 'Asesor y soporte prioritario'],
    ],
];
