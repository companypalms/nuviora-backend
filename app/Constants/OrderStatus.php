<?php

namespace App\Constants;

/**
 * Centralized Order Status constants to avoid hardcoded strings across the system.
 */
class OrderStatus
{
    public const NUEVO                       = 'Nuevo';
    public const ASIGNADO_VENDEDOR           = 'Asignado a vendedor';
    public const LLAMADO_1                   = 'Llamado 1';
    public const LLAMADO_2                   = 'Llamado 2';
    public const LLAMADO_3                   = 'Llamado 3';
    public const ESPERANDO_UBICACION         = 'Esperando Ubicacion';
    public const ASIGNAR_A_AGENCIA           = 'Asignar a agencia';
    public const ASIGNADO_A_REPARTIDOR       = 'Asignado a repartidor';
    public const ASIGNAR_REPARTIDOR          = 'Asignar repartidor';
    public const EN_RUTA                     = 'En ruta';
    public const ENTREGADO                   = 'Entregado';
    public const NOVEDADES                   = 'Novedades';
    public const NOVEDAD_SOLUCIONADA         = 'Novedad Solucionada';
    public const CANCELADO                   = 'Cancelado';
    public const RECHAZADO                   = 'Rechazado';
    public const SIN_STOCK                   = 'Sin Stock';
    public const PROGRAMADO_MAS_TARDE        = 'Programado para mas tarde';
    public const PROGRAMADO_OTRO_DIA         = 'Programado para otro dia';
    public const REPROGRAMADO_HOY            = 'Reprogramado para hoy';
    public const CAMBIO_UBICACION            = 'Cambio de ubicacion';
    public const POR_APROBAR_UBICACION       = 'Por aprobar cambio de ubicacion';
    public const POR_APROBAR_RECHAZO         = 'Por aprobar rechazo';
    /** Todas las agencias de la ciudad están llenas: espera a que alguna libere cupo (Fran §19). */
    public const PENDIENTE_AGENCIA           = 'Pendiente de asignación a agencia';

    /**
     * .241 (pedidos-9; dueño, 14/12/2026: el menú de estados no ofrece estados sin columna, y «Rechazado» tiene la suya): los 20
     * estados con columna en el tablero del Admin, el Gerente y el Master, en el orden de la pantalla. El menú de estados de esos
     * tres ofrece solo estos (más el que ya tiene el pedido). TIENE QUE COINCIDIR con las columnas fijas de
     * nuviora-frontend/src/pages/Orders.tsx (secciones/pedidos-y-reparto › regla 6).
     */
    public const SUPERVISOR_COLUMNS = [
        self::NOVEDADES,
        self::NOVEDAD_SOLUCIONADA,
        self::NUEVO,
        self::SIN_STOCK,
        self::REPROGRAMADO_HOY,
        self::ASIGNADO_VENDEDOR,
        self::LLAMADO_1,
        self::LLAMADO_2,
        self::LLAMADO_3,
        self::ESPERANDO_UBICACION,
        'Confirmado',
        self::PENDIENTE_AGENCIA,
        self::ASIGNAR_A_AGENCIA,
        self::ASIGNADO_A_REPARTIDOR,
        self::EN_RUTA,
        self::PROGRAMADO_MAS_TARDE,
        self::PROGRAMADO_OTRO_DIA,
        self::ENTREGADO,
        self::CANCELADO,
        self::RECHAZADO,
    ];

    /**
     * Terminating statuses where the order is considered "finished" or "stopped".
     */
    public const TERMINAL_STATUSES = [
        self::ENTREGADO,
        self::CANCELADO,
        self::RECHAZADO,
        self::EN_RUTA, // Transitioning to deliverer
        self::NOVEDADES,
        self::NOVEDAD_SOLUCIONADA,
        self::ASIGNAR_A_AGENCIA,
    ];

    /**
     * Statuses that trigger inventory deduction.
     */
    public const DEDUCTION_STATUSES = [
        self::ASIGNAR_A_AGENCIA,
        // 23/12/2026 (dueño: «revisa que no diga que quedan 8 cuando ya los tiene otro pedido»): con el motorizado asignado también aparta.
        // Antes solo conservaba la pieza, y un pedido que la había soltado iba en la calle sin descontarla hasta «En ruta»
        self::ASIGNADO_A_REPARTIDOR,
        self::EN_RUTA,
        self::ENTREGADO,
    ];

    /**
     * Statuses that return inventory if previously deducted.
     */
    public const RETURN_STATUSES = [
        self::NUEVO,
        self::CANCELADO,
        self::RECHAZADO,
        self::ASIGNADO_VENDEDOR,
        self::LLAMADO_1,
        self::LLAMADO_2,
        self::LLAMADO_3,
        self::ESPERANDO_UBICACION,
        // "Programado para más tarde", "Programado para otro día" y "Reprogramado para hoy" no devuelven: la agencia
        // le sigue guardando la pieza a ese cliente (Fran, 15/10/2026). Desde el 03/10 sí la devolvían, la daban por
        // libre y otra orden la tomaba: "el sistema dice que quedan y la agencia dice que no hay".
        self::CAMBIO_UBICACION,
        self::POR_APROBAR_UBICACION,
        self::POR_APROBAR_RECHAZO,
    ];
}
